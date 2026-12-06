<?php

namespace App\Services;

use App\Models\FinanceExpense;
use App\Models\FuelLog;
use App\Models\User;
use App\Policies\FinanceExpensePolicy;
use App\Support\FinanceExpenseContract;
use App\Support\FinanceExpenseResponse;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class FinanceExpenseSynchronization
{
    public function __construct(
        private readonly FinanceExpensePolicy $policy,
        private readonly FinanceExpenseHttpClient $client,
        private readonly FinanceExpenseWorkflow $workflow,
    ) {}

    public function allowed(User $actor): bool
    {
        return $this->policy->assigned($actor, 'view_status') && $this->policy->assigned($actor, 'synchronize')
            && FinanceExpenseContract::transactionId(config('finance_expenses.instance_namespace'), '1') !== null
            && $this->workflow->canRead();
    }

    /** @return array{processed: int, complete: bool} */
    public function run(User $actor): array
    {
        abort_unless($this->allowed($actor), 403);
        $namespace = config('finance_expenses.instance_namespace');
        $checkpointKey = $namespace.':'.$actor->id;
        $lock = Cache::lock('finance:expense:sync:'.$checkpointKey, 180);
        if (! $lock->get()) {
            throw ValidationException::withMessages(['expense' => 'Finance status synchronization is already running.']);
        }

        try {
            return $this->sync($actor, $namespace, $checkpointKey);
        } finally {
            $lock->release();
        }
    }

    private function sync(User $actor, string $namespace, string $checkpointKey): array
    {
        $checkpoints = DB::table('finance_expense_sync_checkpoints');
        $checkpoint = $checkpoints->where('namespace', $checkpointKey)->first();
        if ($checkpoint === null) {
            $earliestOperation = FinanceExpense::query()->where('instance_namespace', $namespace)->whereHas('operations')->min('created_at');
            if ($earliestOperation === null) {
                return ['processed' => 0, 'complete' => true];
            }

            $start = CarbonImmutable::parse($earliestOperation, config('app.timezone'))->utc()->format('Y-m-d\TH:i:s.v\Z');
            $checkpoints->insert(['namespace' => $checkpointKey, 'anchor' => $start, 'watermark' => $start]);
            $checkpoint = $checkpoints->where('namespace', $checkpointKey)->first();
        }

        $deadline = hrtime(true) + 90_000_000_000;
        $seen = json_decode($checkpoint->seen_cursors ?? '[]', true, 4, JSON_THROW_ON_ERROR);
        $progress = json_decode($checkpoint->page_progress ?? '[]', true, 4, JSON_THROW_ON_ERROR);
        $processed = 0;
        $complete = false;
        $cursor = $checkpoint->cursor;
        $watermark = $checkpoint->watermark;
        $timeout = (int) config('finance_expenses.timeout') * 1_000_000_000;
        for ($page = 0; $page < 3 && hrtime(true) + $timeout < $deadline; $page++) {
            $result = $this->client->page($checkpoint->anchor, $cursor);
            if ($result['code'] !== 'ok') {
                break;
            }
            $next = $result['data']['next'];
            if ($next !== null && (count($seen) >= 512 || in_array(hash('sha256', $next), $seen, true))) {
                break;
            }
            $pageKeys = [];
            foreach ($result['data']['items'] as $item) {
                $key = hash('sha256', json_encode($item, JSON_THROW_ON_ERROR));
                $pageKeys[] = $key;
                if (in_array($key, $progress, true)) {
                    continue;
                }
                $expense = FinanceExpense::query()->where('instance_namespace', $namespace)->whereHas('operations')
                    ->where('fleet_transaction_id', $item['fleet_transaction_id'])->first();
                if ($expense === null) {
                    continue;
                }
                $source = FuelLog::find($expense->source_fuel_log_id);
                if ($source === null || ! $this->policy->viewStatus($actor, $source)) {
                    continue;
                }

                if (in_array($item['status'], FinanceExpenseResponse::FUTURE_STATUSES, true)) {
                    $this->workflow->storeContractChange($expense, ['code' => 'contract_change',
                        'status' => $item['status'], 'at' => $item['updated_at'] ?? null]);

                    return ['processed' => $processed, 'complete' => false];
                }

                // The list can be abbreviated. The detail endpoint supplies the authoritative revision and sequence.
                if (hrtime(true) + $timeout >= $deadline) {
                    return ['processed' => $processed, 'complete' => false];
                }
                $detail = $this->client->detail($expense->fleet_transaction_id);
                if ($detail['code'] !== 'ok' || ! $this->workflow->observe($expense->id, $detail['data'])) {
                    $this->workflow->storeContractChange($expense, $detail);

                    return ['processed' => $processed, 'complete' => false];
                }
                $processed++;
                // Detail can be newer than the list snapshot. Only an ordered list timestamp can move the watermark.
                $watermark = max($watermark, $item['updated_at'] ?? $checkpoint->anchor);
                $progress = array_values(array_intersect([...$progress, $key], $pageKeys));
                $checkpoints->where('namespace', $checkpointKey)->update([
                    'page_progress' => json_encode($progress, JSON_THROW_ON_ERROR), 'watermark' => $watermark,
                ]);
            }

            $cursor = $next;
            $complete = $cursor === null;
            if (! $complete) {
                $seen[] = hash('sha256', $cursor);
            }
            $checkpoints->where('namespace', $checkpointKey)->update([
                'anchor' => $complete ? $watermark : $checkpoint->anchor,
                'watermark' => $watermark, 'cursor' => $cursor,
                'seen_cursors' => $complete ? null : json_encode($seen, JSON_THROW_ON_ERROR), 'page_progress' => null,
            ]);
            $progress = [];
            if ($complete) {
                break;
            }
        }

        return ['processed' => $processed, 'complete' => $complete];
    }
}
