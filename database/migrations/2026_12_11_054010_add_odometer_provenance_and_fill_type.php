<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Odometer provenance and fuel fill metadata.
 *
 * vehicles.current_odometer stays NOT NULL (existing contract). The nullable provenance columns
 * say whether that number is a confirmed reading: NULL status on an existing vehicle means it was
 * stored before provenance existed, so a legacy zero stays "unconfirmed" rather than being
 * interpreted as verified or unknown. fuel_logs.fill_type is NULL for every historical record
 * (fill state unknown); nothing is backfilled.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vehicles', function (Blueprint $table) {
            $table->string('odometer_status', 20)->nullable()->after('current_odometer');
            $table->string('odometer_source', 30)->nullable()->after('odometer_status');
            $table->timestamp('odometer_recorded_at')->nullable()->after('odometer_source');
        });

        Schema::table('fuel_logs', function (Blueprint $table) {
            $table->string('fill_type', 10)->nullable()->after('fuel_amount');
        });
    }

    public function down(): void
    {
        Schema::table('fuel_logs', function (Blueprint $table) {
            $table->dropColumn('fill_type');
        });

        Schema::table('vehicles', function (Blueprint $table) {
            $table->dropColumn(['odometer_status', 'odometer_source', 'odometer_recorded_at']);
        });
    }
};
