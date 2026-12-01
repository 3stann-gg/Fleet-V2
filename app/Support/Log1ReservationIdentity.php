<?php

namespace App\Support;

use App\Models\Reservation;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;

class Log1ReservationIdentity
{
    public const CREATION_DESCRIPTION = 'Created LOG 1 reservation ';

    public static function historicalBookings(Connection $connection): Builder
    {
        return $connection->table('audit_logs')->where('module', 'Reservation Management')
            ->where('action', 'Created')->where('auditable_type', Reservation::class)
            ->whereLike('description', self::CREATION_DESCRIPTION.'%.', caseSensitive: true);
    }

    public static function digest(string $source, string $deliveryId): string
    {
        return hash('sha256', json_encode([$source, $deliveryId], JSON_THROW_ON_ERROR));
    }

    public static function link(Reservation $reservation): ?object
    {
        $connection = $reservation->getConnection();
        if (! $connection->getSchemaBuilder()->hasTable('log1_delivery_reservations')) {
            return null;
        }

        $link = $connection->table('log1_delivery_reservations')->where('reservation_id', $reservation->id)
            ->first(['source', 'delivery_id', 'receiving_point']);
        $identity = $reservation->log1_delivery_identity;

        return $link !== null && ($identity === null || hash_equals($identity, self::digest($link->source, $link->delivery_id)))
            ? $link : null;
    }

    public static function requiresInternalRouting(Reservation $reservation): bool
    {
        return $reservation->log1_delivery_identity !== null
            || self::link($reservation) !== null
            || self::hasBookingAudit($reservation);
    }

    private static function hasBookingAudit(Reservation $reservation): bool
    {
        return self::historicalBookings($reservation->getConnection())->where('auditable_id', $reservation->id)->exists();
    }
}
