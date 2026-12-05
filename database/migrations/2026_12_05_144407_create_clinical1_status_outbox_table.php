<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('clinical1_status_outbox', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('receipt_id')->constrained('clinical1_dispatch_receipts')->restrictOnDelete();
            $table->uuid('event_id')->unique();
            $table->string('status', 12);
            $table->text('body');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('available_at');
            $table->uuid('claim_token')->nullable();
            $table->timestamp('leased_until')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->string('failure_code', 32)->nullable();
            $table->timestamps();
            $table->unique(['receipt_id', 'status']);
            $table->index(['delivered_at', 'failed_at', 'available_at'], 'clinical1_status_outbox_available');
        });
    }

    public function down(): void
    {
        if (DB::table('clinical1_status_outbox')->exists()) {
            throw new RuntimeException('Retain Clinic 1 status delivery history when rolling back application code.');
        }

        Schema::dropIfExists('clinical1_status_outbox');
    }
};
