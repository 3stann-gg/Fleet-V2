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
            $table->json('location_refs')->nullable();
            $table->timestamp('pickup_arrived_at')->nullable();
            $table->timestamp('boarded_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamp('cancellation_requested_at')->nullable();
            $table->timestamp('driver_stop_confirmed_at')->nullable();
            $table->string('cancellation_reason_code', 40)->nullable();
            $table->boolean('cancellation_notification_queued')->default(false);
        });
    }

    public function down(): void
    {
        if (DB::table('clinical1_dispatch_receipts')->whereNotNull('location_refs')
            ->orWhereNotNull('pickup_arrived_at')->orWhereNotNull('boarded_at')->orWhereNotNull('cancellation_requested_at')->orWhereNotNull('cancelled_at')->exists()) {
            throw new RuntimeException('Retain Clinic 1 location and lifecycle history on application rollback.');
        }

        Schema::table('clinical1_dispatch_receipts', function (Blueprint $table): void {
            $table->dropColumn(['location_refs', 'pickup_arrived_at', 'boarded_at', 'cancelled_at',
                'cancellation_requested_at', 'driver_stop_confirmed_at', 'cancellation_reason_code', 'cancellation_notification_queued']);
        });
    }
};
