<?php

namespace App\Console\Commands;

use App\Services\Clinical1\StatusOutbox;
use App\Services\Clinical1\StatusWebhookClient;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class DeliverClinical1Status extends Command
{
    protected $signature = 'clinical1:deliver-status
        {--inspect : List unresolved failed events}
        {--reconcile-acknowledged= : Mark an event delivered after confirming its event UUID and status with Clinic 1}';

    protected $description = 'Process a bounded batch of Clinic 1 status events or inspect failed deliveries';

    public function handle(StatusOutbox $outbox, StatusWebhookClient $client): int
    {
        $reconcile = $this->option('reconcile-acknowledged');
        if (is_string($reconcile)) {
            if (! $outbox->reconcileAcknowledged($reconcile)) {
                $this->error('No unresolved failed event matched the confirmed event UUID.');

                return self::FAILURE;
            }
            $this->info('Clinic 1 acknowledgement reconciled. No webhook was sent.');

            return self::SUCCESS;
        }

        if ($this->option('inspect')) {
            $events = DB::table('clinical1_status_outbox')->whereNotNull('failed_at')->whereNull('delivered_at')
                ->orderBy('id')->limit(50)->get(['event_id', 'receipt_id', 'status', 'attempts', 'failure_code']);
            $this->table(['Event ID', 'Receipt ID', 'Status', 'Attempts', 'Failure code'],
                $events->map(fn (object $event): array => (array) $event)->all());

            return self::SUCCESS;
        }

        if (! $outbox->deliveryEnabled()) {
            $this->info('Clinic 1 outbound status delivery is disabled.');

            return self::SUCCESS;
        }

        for ($processed = 0; $processed < 20 && $outbox->deliverNext($client); $processed++) {
        }
        $this->info("Processed {$processed} Clinic 1 delivery attempts.");

        return self::SUCCESS;
    }
}
