<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clinical1_dispatch_receipts', function (Blueprint $table): void {
            $table->timestamp('pickup_departed_at')->nullable();
            $table->timestamp('destination_departed_at')->nullable();
            $table->timestamp('safe_delivered_at')->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('clinical1_dispatch_receipts')->whereNotNull('pickup_departed_at')
            ->orWhereNotNull('destination_departed_at')->orWhereNotNull('safe_delivered_at')->exists()) {
            throw new RuntimeException('Retain Clinic 1 journey confirmations during application rollback.');
        }

        Schema::table('clinical1_dispatch_receipts', function (Blueprint $table): void {
            $table->dropColumn(['pickup_departed_at', 'destination_departed_at', 'safe_delivered_at']);
        });
    }
};
