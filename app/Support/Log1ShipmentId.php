<?php

namespace App\Support;

final class Log1ShipmentId
{
    public static function isValid(mixed $value): bool
    {
        return is_string($value)
            && preg_match('/\A[1-9][0-9]{0,18}\z/', $value) === 1
            && (strlen($value) < 19 || strcmp($value, '9223372036854775807') <= 0);
    }
}
