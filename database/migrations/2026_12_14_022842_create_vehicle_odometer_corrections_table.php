<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Approved odometer corrections (risk R-13). The current odometer is forward-only, so a mistyped
 * high reading can only be lowered through a reasoned request that a different, authorized user
 * approves. Each row keeps the reading it was requested against; history is never rewritten.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vehicle_odometer_corrections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vehicle_id')->constrained('vehicles')->cascadeOnDelete();
            $table->string('status', 20)->default('pending');
            $table->decimal('current_reading_km', 10, 2);
            $table->string('current_source', 30)->nullable();
            $table->timestamp('current_recorded_at')->nullable();
            $table->decimal('corrected_reading_km', 10, 2);
            $table->text('reason');
            $table->string('evidence_reference')->nullable();
            $table->foreignId('requested_by')->constrained('users');
            $table->foreignId('reviewed_by')->nullable()->constrained('users');
            $table->timestamp('reviewed_at')->nullable();
            $table->text('review_note')->nullable();
            $table->timestamps();

            $table->index(['vehicle_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vehicle_odometer_corrections');
    }
};
