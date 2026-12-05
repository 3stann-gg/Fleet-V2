<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('clinical1_dispatch_receipts', function (Blueprint $table): void {
            $table->id();
            $table->uuid('external_id')->unique();
            $table->char('idempotency_digest', 64)->unique();
            $table->char('reference_digest', 64)->unique();
            $table->char('payload_digest', 64);
            $table->string('request_ref', 191);
            $table->string('priority', 9);
            $table->string('pickup_zone', 13);
            $table->string('destination_zone', 13);
            $table->json('needs');
            $table->unsignedTinyInteger('passenger_count');
            $table->string('status', 9)->default('REQUESTED');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clinical1_dispatch_receipts');
    }
};
