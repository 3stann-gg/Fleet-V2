<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reservation_number_sequences', function (Blueprint $table) {
            $table->string('prefix', 12)->primary();
        });

        Schema::create('log1_delivery_reservations', function (Blueprint $table) {
            $table->string('source', 20);
            $deliveryId = $table->string('delivery_id', 255);
            if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
                $deliveryId->charset('ascii')->collation('ascii_bin');
            }
            $table->primary(['source', 'delivery_id']);
            $table->foreignId('reservation_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->string('intent_digest', 64);
            $table->string('receiving_department')->nullable();
            $table->string('receiving_point')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('log1_delivery_reservations');
        Schema::dropIfExists('reservation_number_sequences');
    }
};
