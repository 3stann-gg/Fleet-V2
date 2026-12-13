<?php

namespace App\Console\Commands;

use App\Services\Clinical1\ActivationConfiguration;
use App\Services\Clinical1\StatusOutbox;
use App\Services\Clinical1\StatusWebhookClient;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class DeliverClinical1Status extends Command
{
    protected $signature = 'clinical1:deliver-status
        {--inspect : List unresolved failed events}
        {--diagnose : Report activation flag conflicts and held events without sending}
        {--reconcile-acknowledged= : Mark a failed event delivered after Clinic 1 confirms the acknowledgement}
        {--confirmed-status= : Status acknowledged by Clinic 1}
        {--evidence-ref= : Opaque approved change record reference}';

    protected $description = 'Process a bounded batch of Clinic 1 status events or inspect failed deliveries';

    public function handle(StatusOutbox $outbox, StatusWebhookClient $client): int
    {
        $reconcile = $this->option('reconcile-acknowledged');
        if (is_string($reconcile)) {
            $status = $this->option('confirmed-status');
            $evidence = $this->option('evidence-ref');
            if (! is_string($status) || ! is_string($evidence)) {
                $this->error('Supply the confirmed status and approved change record reference.');

                return self::FAILURE;
            }
            if (! $outbox->reconcileAcknowledged($reconcile, $status, $evidence)) {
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

        if ($this->option('diagnose')) {
            return $this->diagnose($outbox);
        }

        $conflicts = ActivationConfiguration::conflicts();
        if ($conflicts !== []) {
            $this->error('Clinic 1 outbound status delivery is blocked by an incompatible configuration: '.implode(', ', array_keys($conflicts)).'.');

            return self::FAILURE;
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

    /**
     * Report the allowlisted switches, incompatible combinations, and held events without sending anything.
     */
    private function diagnose(StatusOutbox $outbox): int
    {
        $switches = [
            'enabled', 'inbound_enabled', 'preview_enabled', 'reservation_creation_enabled', 'transport_milestones_enabled',
            'cancellation_enabled', 'status_outbox_enabled', 'status_webhook_enabled', 'lifecycle_delivery_approved', 'boarding_delivery_approved',
        ];
        $this->table(['Switch', 'Enabled'], array_map(
            fn (string $switch): array => [$switch, config("clinical1.{$switch}") === true ? 'yes' : 'no'],
            $switches,
        ));
        $this->line('Webhook credentials configured: '.(filled(config('clinical1.webhook_api_key')) && filled(config('clinical1.webhook_signing_secret')) ? 'yes' : 'no'));
        $this->line('Outbound delivery enabled: '.($outbox->deliveryEnabled() ? 'yes' : 'no'));
        $this->line('Provider boarding receiver support is not verified by configuration. Confirm it with joint test evidence.');

        $conflicts = ActivationConfiguration::conflicts();
        foreach ($conflicts as $code => $message) {
            $this->error("{$code}: {$message}");
        }
        if ($conflicts === []) {
            $this->info('No incompatible Clinic 1 activation flags.');
        }

        $this->table(['Event ID', 'Receipt ID', 'Status', 'Attempts', 'Held because'], $outbox->heldEvents());

        return $conflicts === [] ? self::SUCCESS : self::FAILURE;
    }
}
