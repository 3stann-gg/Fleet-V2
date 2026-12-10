<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive acquisition and intake fields used for initial maintenance planning.
 * All columns are nullable and nothing is backfilled: an existing vehicle stays
 * "not recorded" until authorized personnel enter verified values.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vehicles', function (Blueprint $table) {
            $table->decimal('acquisition_odometer', 12, 2)->nullable()->after('acquisition_date');
            $table->string('maintenance_history_status', 20)->nullable()->after('acquisition_odometer');
            $table->date('last_verified_service_date')->nullable()->after('maintenance_history_status');
            $table->decimal('last_verified_service_odometer', 12, 2)->nullable()->after('last_verified_service_date');
            $table->text('known_maintenance_issues')->nullable()->after('last_verified_service_odometer');
        });
    }

    public function down(): void
    {
        Schema::table('vehicles', function (Blueprint $table) {
            $table->dropColumn([
                'acquisition_odometer',
                'maintenance_history_status',
                'last_verified_service_date',
                'last_verified_service_odometer',
                'known_maintenance_issues',
            ]);
        });
    }
};
