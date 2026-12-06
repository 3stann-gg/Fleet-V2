<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

abstract class ImmutableFinanceExpenseRecord extends Model
{
    public const UPDATED_AT = null;

    protected static function booted(): void
    {
        $refuse = static fn () => throw new LogicException('Finance expense history is append-only.');
        static::updating($refuse);
        static::deleting($refuse);
    }
}
