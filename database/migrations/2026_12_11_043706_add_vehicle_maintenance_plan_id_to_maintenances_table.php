<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Optional link from a maintenance work order to the plan it fulfils. Existing records
 * keep a null link and behave exactly as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('maintenances', function (Blueprint $table) {
            $table->foreignId('vehicle_maintenance_plan_id')
                ->nullable()
                ->after('vehicle_id')
                ->constrained('vehicle_maintenance_plans')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('maintenances', function (Blueprint $table) {
            $table->dropConstrainedForeignId('vehicle_maintenance_plan_id');
        });
    }
};
