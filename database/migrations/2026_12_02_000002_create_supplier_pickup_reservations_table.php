<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supplier_pickup_reservations', function (Blueprint $table): void {
            $table->char('asn_key', 64)->primary();
            $table->char('delivery_key', 64)->unique();
            $table->string('asn_number');
            $table->string('delivery_id');
            $table->char('intent_digest', 64);
            $table->string('pickup_point');
            $table->string('receiving_facility');
            $table->foreignId('reservation_id')->nullable()->unique()->constrained('reservations')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('supplier_pickup_reservations')->exists()) {
            throw new RuntimeException('Keep supplier pickup links when reverting application code.');
        }

        Schema::dropIfExists('supplier_pickup_reservations');
    }
};
