<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FleetSetting extends Model
{
    protected $fillable = [
        'settings',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'settings' => 'array',
        ];
    }

    /** Primary key claimed by the first settings record of an installation. */
    public const FIRST_RECORD_ID = 1;

    /**
     * Locks the current settings record inside the caller's transaction, creating the first
     * record when the installation has none. Simultaneous first saves all claim the same primary
     * key, so the database keeps exactly one record: the others wait for it and then lock and
     * update that record instead of each inserting a record of their own.
     */
    public static function lockCurrentForUpdate(): self
    {
        $current = static::query()->latest('id')->lockForUpdate()->first();

        if ($current !== null) {
            return $current;
        }

        static::query()->insertOrIgnore([
            'id' => self::FIRST_RECORD_ID,
            'settings' => '[]',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return static::query()->latest('id')->lockForUpdate()->firstOrFail();
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(
            User::class,
            'updated_by'
        );
    }
}
