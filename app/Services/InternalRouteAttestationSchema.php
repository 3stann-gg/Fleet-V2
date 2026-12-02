<?php

namespace App\Services;

use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use UnexpectedValueException;

final class InternalRouteAttestationSchema
{
    public const TABLE = 'internal_route_estimate_attestations';

    private const INDEXES = [
        'ir_att_route_rev_uq' => [['route_plan_id', 'estimate_revision'], true],
        'ir_att_provenance_uq' => [['route_estimate_provenance_id'], true],
        'ir_att_reservation_idx' => [['reservation_id'], false],
        'ir_att_actor_idx' => [['attested_by_user_id'], false],
    ];

    private const FOREIGN_KEYS = [
        'ir_att_route_fk' => ['route_plan_id', 'route_plans', 'restrict'],
        'ir_att_reservation_fk' => ['reservation_id', 'reservations', 'restrict'],
        'ir_att_provenance_fk' => ['route_estimate_provenance_id', 'route_estimate_provenances', 'restrict'],
        'ir_att_actor_fk' => ['attested_by_user_id', 'users', 'set null'],
    ];

    public function addConstraints(Blueprint $table, ?array $names = null): void
    {
        $names ??= array_keys(self::INDEXES + self::FOREIGN_KEYS);
        foreach (array_intersect_key(self::INDEXES, array_flip($names)) as $name => [$columns, $unique]) {
            $unique ? $table->unique($columns, $name) : $table->index($columns, $name);
        }
        foreach (array_intersect_key(self::FOREIGN_KEYS, array_flip($names)) as $name => [$column, $target, $onDelete]) {
            $table->foreign($column, $name)->references('id')->on($target)->onDelete($onDelete);
        }
    }

    public function repair(Connection $connection): void
    {
        $missing = $this->missingConstraints($connection);
        if ($missing !== []) {
            // MySQL commits each DDL statement. Retry only missing constraints and let the database validate retained rows.
            $connection->getSchemaBuilder()->table(self::TABLE, fn (Blueprint $table) => $this->addConstraints($table, $missing));
            $this->require($this->missingConstraints($connection) === []);
        }
    }

    public function installed(Connection $connection): bool
    {
        if (! $connection->getSchemaBuilder()->hasTable(self::TABLE)) {
            return false;
        }

        try {
            return $this->missingConstraints($connection) === [];
        } catch (UnexpectedValueException) {
            return false;
        }
    }

    /** @return list<string> */
    private function missingConstraints(Connection $connection): array
    {
        $schema = $connection->getSchemaBuilder();
        $sqlite = $connection->getDriverName() === 'sqlite';
        $prefix = $connection->getTablePrefix();
        if ($sqlite) {
            $this->require((int) $connection->selectOne('PRAGMA foreign_keys', [], false)->foreign_keys === 1);
        } else {
            $engine = $connection->selectOne(
                'SELECT ENGINE AS engine FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?',
                [$prefix.self::TABLE], false,
            )?->engine;
            $this->require(strtolower((string) $engine) === 'innodb' && (int) $connection->scalar('SELECT @@foreign_key_checks', [], false) === 1);
        }

        $columns = collect($schema->getColumns(self::TABLE))->keyBy('name');
        $unsignedId = $sqlite ? 'integer' : 'bigint unsigned';
        $types = [
            'id' => $unsignedId, 'route_plan_id' => $unsignedId, 'reservation_id' => $unsignedId,
            'route_estimate_provenance_id' => $unsignedId, 'estimate_revision' => $unsignedId, 'attested_by_user_id' => $unsignedId,
            'route_snapshot_hash' => $sqlite ? 'varchar' : 'char(64)', 'measurement_method' => $sqlite ? 'varchar' : 'varchar(40)',
            'verification_notes' => 'text', 'same_campus_confirmed' => 'tinyint(1)',
            'attested_at_utc' => $sqlite ? 'datetime' : 'datetime(6)',
            'created_at' => $sqlite ? 'datetime' : 'timestamp(6)', 'updated_at' => $sqlite ? 'datetime' : 'timestamp(6)',
        ];
        $this->require($columns->count() === count($types));
        foreach ($types as $name => $type) {
            $column = $columns[$name] ?? null;
            $actualType = $column['type'] ?? '';
            if ($type === 'bigint unsigned') {
                $actualType = preg_replace('/\Abigint\([1-9][0-9]{0,2}\) unsigned\z/', 'bigint unsigned', $actualType);
            }
            $nullable = in_array($name, ['attested_by_user_id', 'created_at', 'updated_at'], true);
            $this->require($column !== null && $actualType === $type
                && ($name === 'id' && $sqlite || $column['nullable'] === $nullable));
        }
        $this->require($columns['id']['auto_increment']);

        $indexes = collect($schema->getIndexes(self::TABLE))->keyBy('name');
        $this->require($indexes->contains(fn (array $index): bool => $index['primary'] && $index['columns'] === ['id']));
        $missing = [];
        foreach (self::INDEXES as $name => [$fields, $unique]) {
            $index = $indexes[$name] ?? null;
            if ($index === null) {
                $missing[] = $name;

                continue;
            }
            $this->require($index['columns'] === $fields && $index['unique'] === $unique);
        }

        $foreign = collect($schema->getForeignKeys(self::TABLE));
        $this->require($foreign->count() <= count(self::FOREIGN_KEYS));
        foreach (self::FOREIGN_KEYS as $name => [$field, $target, $deletion]) {
            $matches = $foreign->filter(fn (array $key): bool => $key['name'] === $name || $key['columns'] === [$field]);
            $this->require($matches->count() <= 1);
            $key = $matches->first();
            if ($key === null) {
                $missing[] = $name;

                continue;
            }
            $this->require(($sqlite || $key['name'] === $name && $key['foreign_schema'] === $connection->getDatabaseName())
                && $key['columns'] === [$field] && $key['foreign_table'] === $prefix.$target
                && $key['foreign_columns'] === ['id'] && $key['on_delete'] === $deletion
                && in_array($key['on_update'], ['restrict', 'no action'], true));
        }
        $matchedForeign = array_intersect(array_keys(self::FOREIGN_KEYS), $missing);
        $this->require($foreign->count() === count(self::FOREIGN_KEYS) - count($matchedForeign));

        return $missing;
    }

    private function require(bool $condition): void
    {
        if (! $condition) {
            throw new UnexpectedValueException('Internal route attestation schema requires manual review. Existing rows were retained.');
        }
    }
}
