<?php

use App\Services\Log1ReservationReconciliation;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (! Schema::hasTable('log1_delivery_reservations')) {
            throw new RuntimeException('LOG 1 delivery links are required to backfill reservation identities.');
        }
        $reconciliation = new Log1ReservationReconciliation;
        $reconciliation->assertBookingPaused();
        if (! Schema::hasColumn('reservations', 'log1_delivery_identity')) {
            Schema::table('reservations', function (Blueprint $table): void {
                $table->char('log1_delivery_identity', 64)->nullable();
            });
        }

        $connection = DB::connection();
        $reconciliation->installBookingGuards($connection);
        if ($reconciliation->reconcile($connection, repair: true)['issues'] !== []) {
            throw new RuntimeException('LOG 1 bookings require manual reconciliation. Run log1:routes-preflight after draining writers.');
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasColumn('reservations', 'log1_delivery_identity')) {
            throw new RuntimeException('Cannot remove retained LOG 1 reservation identities.');
        }
    }
};
