<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('clinical1_reservation_links', function (Blueprint $table): void {
            $table->foreignId('receipt_id')->primary()->constrained('clinical1_dispatch_receipts')->restrictOnDelete();
            $table->foreignId('reservation_id')->unique()->constrained('reservations')->restrictOnDelete();
            $table->foreignId('reviewed_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        if (DB::table('clinical1_reservation_links')->exists()) {
            throw new RuntimeException('Keep Clinical 1 reservation links when reverting application code.');
        }

        Schema::dropIfExists('clinical1_reservation_links');
    }
};
