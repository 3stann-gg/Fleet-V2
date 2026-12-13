<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Driver criteria records (panel correction #15). Both columns are nullable and nothing is
 * backfilled: a driver without a recorded medical certificate, or an ambulance driver without
 * a recorded driving start date, cannot be assigned until authorized staff enter the values.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('drivers', function (Blueprint $table) {
            $table->date('medical_certificate_expiry')->nullable()->after('license_expiry');
            $table->date('driving_since')->nullable()->after('experience');
        });
    }

    public function down(): void
    {
        Schema::table('drivers', function (Blueprint $table) {
            $table->dropColumn(['medical_certificate_expiry', 'driving_since']);
        });
    }
};
