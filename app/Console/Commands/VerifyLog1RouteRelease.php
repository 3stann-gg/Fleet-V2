<?php

namespace App\Console\Commands;

use App\Services\InternalRouteAttestationSchema;
use App\Services\Log1ReservationReconciliation;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use LogicException;
use UnexpectedValueException;

class VerifyLog1RouteRelease extends Command
{
    private const MIGRATIONS = [
        '2026_12_01_124844_create_internal_route_estimate_attestations_table',
        '2026_12_01_141130_add_log1_delivery_identity_to_reservations_table',
    ];

    protected $signature = 'log1:routes-preflight
        {--database= : Fleet database connection name}
        {--writers-drained : Confirm booking writers are paused and in-flight requests have drained}
        {--reconcile : Fill missing identities only from existing valid delivery links}';

    protected $description = 'Verify LOG 1 route schema and detect bookings that require manual reconciliation';

    public function handle(Log1ReservationReconciliation $reconciliation, InternalRouteAttestationSchema $attestations): int
    {
        if (! $this->option('writers-drained')) {
            $this->error('Pause booking writes on all instances, drain requests and workers, then confirm with --writers-drained.');

            return self::FAILURE;
        }

        $connection = DB::connection($this->option('database'));
        try {
            $reconciliation->assertBookingPaused();
            if (! $attestations->installed($connection)) {
                $this->error('Internal route attestation storage is incomplete. Recover the migration before proceeding.');

                return self::FAILURE;
            }
            $result = $reconciliation->reconcile($connection, repair: (bool) $this->option('reconcile'));
            $ledgerRecorded = $connection->table(config('database.migrations.table', 'migrations'))
                ->useWritePdo()->whereIn('migration', self::MIGRATIONS)->distinct()->count('migration') === count(self::MIGRATIONS);
        } catch (LogicException|UnexpectedValueException $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        } catch (QueryException $error) {
            $this->error('LOG 1 database verification failed. Database error code '.($error->errorInfo[1] ?? 'unavailable').'.');

            return self::FAILURE;
        }

        $this->line('Identities repaired: '.$result['repaired']);
        foreach ($result['issues'] as $reason => $issue) {
            $ids = implode(', ', $issue['reservation_ids']);
            $this->error($reason.': '.$issue['count'].($ids === '' ? '' : ' (reservation IDs: '.$ids.')'));
        }
        if (! $ledgerRecorded) {
            $this->error('Both LOG 1 route migrations must be recorded. Rerun migrate and repeat preflight.');
        }

        return $result['issues'] === [] && $ledgerRecorded ? self::SUCCESS : self::FAILURE;
    }
}
