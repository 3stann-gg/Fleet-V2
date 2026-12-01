<?php

namespace App\Console\Commands;

use App\Services\SupplierPickupPoller;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('log2:supplier-pickups:poll {--status : Show monitoring without contacting HIMS}')]
#[Description('Read active HIMS supplier pickups and record scan health')]
class PollSupplierPickups extends Command
{
    public function handle(SupplierPickupPoller $poller): int
    {
        if ($this->option('status')) {
            $this->line(json_encode($poller->status(), JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }

        $result = $poller->poll();
        $this->line(json_encode(['result' => $result, ...$poller->status()], JSON_THROW_ON_ERROR));

        return in_array($result, ['complete', 'disabled', 'backoff', 'overlapping'], true) ? self::SUCCESS : self::FAILURE;
    }
}
