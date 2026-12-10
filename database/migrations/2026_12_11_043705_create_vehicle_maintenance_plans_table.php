<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Explicitly configured preventive maintenance plans. A plan holds the interval basis
 * (manufacturer or authorized personnel), an anchor (last service or acquisition) and
 * optional time and mileage intervals. No plan is created for existing vehicles.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vehicle_maintenance_plans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vehicle_id')->constrained()->cascadeOnDelete();
            $table->string('plan_type', 20);
            $table->string('status', 20)->default('active');
            $table->string('vehicle_condition', 20)->nullable();
            $table->unsignedSmallInteger('time_interval_value')->nullable();
            $table->string('time_interval_unit', 10)->nullable();
            $table->boolean('preserve_month_end')->default(false);
            $table->unsignedInteger('mileage_interval_km')->nullable();
            $table->string('basis_source', 40);
            $table->string('basis_reference', 255);
            $table->date('anchor_date')->nullable();
            $table->decimal('anchor_odometer', 12, 2)->nullable();
            $table->foreignId('last_completed_maintenance_id')->nullable()->constrained('maintenances')->nullOnDelete();
            $table->timestamp('completed_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['vehicle_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vehicle_maintenance_plans');
    }
};
