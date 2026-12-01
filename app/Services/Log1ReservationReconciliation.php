<?php

namespace App\Services;

use App\Support\Log1ReservationIdentity;
use Illuminate\Database\Connection;
use LogicException;
use UnexpectedValueException;

final class Log1ReservationReconciliation
{
    private const LINK_TABLE = 'log1_delivery_reservations';

    private const TRIGGERS = [
        'log1_identity_before_insert' => 'INSERT',
        'log1_identity_before_update' => 'UPDATE',
    ];

    public function assertBookingPaused(): void
    {
        if (config('services.log1.delivery_booking_enabled')) {
            throw new LogicException('Disable LOG1_DELIVERY_BOOKING_ENABLED and drain the booking writers before proceeding.');
        }
    }

    public function installBookingGuards(Connection $connection): void
    {
        $this->bookingGuards($connection, install: true);
    }

    /** @return array{repaired: int, issues: array<string, array{count: int, reservation_ids: list<int>}>} */
    public function reconcile(Connection $connection, bool $repair = false): array
    {
        $this->assertBookingPaused();
        $schema = $connection->getSchemaBuilder();
        $identity = collect($schema->getColumns('reservations'))->firstWhere('name', 'log1_delivery_identity');
        if (! $schema->hasTable(self::LINK_TABLE) || ! $schema->hasTable('audit_logs')
            || ! ($identity['nullable'] ?? false)
            || $identity['type'] !== ($this->usesMySql($connection) ? 'char(64)' : 'varchar')) {
            throw new LogicException('LOG 1 reservation identity storage is unavailable or incomplete.');
        }
        $this->bookingGuards($connection);

        if ($this->usesMySql($connection)) {
            if ($connection->transactionLevel() !== 0) {
                throw new LogicException('LOG 1 reconciliation must own its MySQL transaction.');
            }
            $connection->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        }

        return $connection->transaction(function () use ($connection, $repair): array {
            if ($this->usesMySql($connection)) {
                // A full primary-index locking read drains existing claims and locks every gap, including an empty table.
                $connection->table(self::LINK_TABLE)->select('reservation_id')->forceIndex('PRIMARY')
                    ->lockForUpdate()->cursor()->count();
            }

            return $this->scan($connection, $repair);
        });
    }

    /** @return array{repaired: int, issues: array<string, array{count: int, reservation_ids: list<int>}>} */
    private function scan(Connection $connection, bool $repair): array
    {
        $issues = [];
        $repaired = 0;
        $addIssue = function (string $kind, ?int $id = null, int $count = 1) use (&$issues): void {
            $issues[$kind] ??= ['count' => 0, 'reservation_ids' => []];
            $issues[$kind]['count'] += $count;
            if ($id !== null && count($issues[$kind]['reservation_ids']) < 20) {
                $issues[$kind]['reservation_ids'][] = $id;
            }
        };

        $unclaimed = $connection->table(self::LINK_TABLE)->whereNull('reservation_id')->count();
        if ($unclaimed > 0) {
            $addIssue('unclaimed_link', count: $unclaimed);
        }

        $connection->table(self::LINK_TABLE)->leftJoin('reservations', 'reservations.id', '=', self::LINK_TABLE.'.reservation_id')
            ->whereNotNull(self::LINK_TABLE.'.reservation_id')
            ->select([self::LINK_TABLE.'.reservation_id', self::LINK_TABLE.'.source', self::LINK_TABLE.'.delivery_id',
                'reservations.id', 'reservations.log1_delivery_identity'])
            ->chunkById(500, function ($links) use ($connection, $repair, $addIssue, &$repaired): void {
                $missing = [];
                foreach ($links as $link) {
                    $id = (int) $link->reservation_id;
                    if ($link->id === null || ! in_array($link->source, ['log1-staging', 'log1-production'], true)
                        || ! Log1DeliveryClient::validDeliveryId($link->delivery_id)) {
                        $addIssue('invalid_link', $id);

                        continue;
                    }

                    $expected = Log1ReservationIdentity::digest($link->source, $link->delivery_id);
                    if ($link->log1_delivery_identity === null && $repair) {
                        $missing[$id] = $expected;
                    } elseif ($link->log1_delivery_identity === null) {
                        $addIssue('missing_identity', $id);
                    } elseif (! hash_equals($expected, $link->log1_delivery_identity)) {
                        $addIssue('mismatched_identity', $id);
                    }
                }

                if ($missing !== []) {
                    $repaired += $this->fillMissing($connection, $missing);
                }
            }, self::LINK_TABLE.'.reservation_id', 'reservation_id');

        $audited = Log1ReservationIdentity::historicalBookings($connection)->whereNotNull('auditable_id')->select('auditable_id');
        $unlinked = $connection->table('reservations')->whereNotExists(
            $connection->table(self::LINK_TABLE)->select('reservation_id')->whereColumn(self::LINK_TABLE.'.reservation_id', 'reservations.id'),
        );
        (clone $unlinked)->where(fn ($query) => $query->whereNotNull('log1_delivery_identity')->orWhereIn('id', clone $audited))
            ->select('id')->chunkById(500, function ($rows) use ($addIssue): void {
                foreach ($rows as $row) {
                    $addIssue('missing_link', (int) $row->id);
                }
            });
        $unlinked->whereNull('log1_delivery_identity')->whereNull('shipment_id')
            ->whereIn('request_type', ['medical_supply_delivery', 'Supply Delivery'])->whereNotIn('id', $audited)
            ->select('id')->chunkById(500, function ($rows) use ($addIssue): void {
                foreach ($rows as $row) {
                    $addIssue('unclassified_supply', (int) $row->id);
                }
            });

        return ['repaired' => $repaired, 'issues' => $issues];
    }

    /** @param array<int, string> $missing */
    private function fillMissing(Connection $connection, array $missing): int
    {
        $table = $connection->getQueryGrammar()->wrapTable('reservations');
        $choices = implode(' ', array_fill(0, count($missing), 'WHEN ? THEN ?'));
        $ids = implode(', ', array_fill(0, count($missing), '?'));
        $bindings = [];
        foreach ($missing as $id => $identity) {
            array_push($bindings, $id, $identity);
        }
        $updated = $connection->update(
            "UPDATE {$table} SET log1_delivery_identity = CASE id {$choices} END WHERE id IN ({$ids}) AND log1_delivery_identity IS NULL",
            [...$bindings, ...array_keys($missing)],
        );
        if ($updated !== count($missing)) {
            throw new UnexpectedValueException('The linked reservations changed during LOG 1 reconciliation. Drain the writers and retry.');
        }

        return $updated;
    }

    private function bookingGuards(Connection $connection, bool $install = false): void
    {
        if (! $this->usesMySql($connection)) {
            return;
        }

        $prefix = $connection->getTablePrefix();
        $tables = [$prefix.self::LINK_TABLE, $prefix.'reservations', $prefix.'audit_logs'];
        $count = (int) $connection->scalar(
            "SELECT COUNT(*) FROM information_schema.tables WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (?, ?, ?) AND ENGINE = 'InnoDB'",
            $tables, false,
        );
        if ($count !== count($tables) || (int) $connection->scalar('SELECT @@foreign_key_checks', [], false) !== 1) {
            throw new LogicException('LOG 1 reconciliation requires InnoDB tables and enabled foreign key checks.');
        }

        $grammar = $connection->getQueryGrammar();
        $reservations = $grammar->wrapTable('reservations');
        $links = $grammar->wrapTable(self::LINK_TABLE);
        $body = <<<SQL
            BEGIN
                IF NEW.reservation_id IS NOT NULL AND NOT EXISTS (
                    SELECT 1 FROM {$reservations} WHERE id = NEW.reservation_id
                    AND BINARY log1_delivery_identity = BINARY SHA2(CONCAT('[', JSON_QUOTE(NEW.source), ',', JSON_QUOTE(NEW.delivery_id), ']'), 256)
                ) THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'LOG 1 booking requires a matching durable identity';
                END IF;
            END
            SQL;
        foreach (self::TRIGGERS as $name => $event) {
            $name = $prefix.$name;
            $existing = $connection->selectOne(
                'SELECT event_object_table AS tbl, action_timing AS timing, event_manipulation AS operation, action_statement AS body
                FROM information_schema.triggers WHERE trigger_schema = DATABASE() AND trigger_name = ?',
                [$name], false,
            );
            if ($existing === null && $install) {
                $connection->unprepared("CREATE TRIGGER {$grammar->wrap($name)} BEFORE {$event} ON {$links} FOR EACH ROW {$body}");

                continue;
            }
            $normalize = fn (string $sql): string => preg_replace('/\s+/', ' ', trim($sql));
            if ($existing === null || $existing->tbl !== $prefix.self::LINK_TABLE
                || $existing->timing !== 'BEFORE' || $existing->operation !== $event
                || $normalize($existing->body) !== $normalize($body)) {
                throw new LogicException('LOG 1 booking write guards are missing or incompatible.');
            }
        }
    }

    private function usesMySql(Connection $connection): bool
    {
        return in_array($connection->getDriverName(), ['mysql', 'mariadb'], true);
    }
}
