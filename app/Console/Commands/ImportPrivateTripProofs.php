<?php

namespace App\Console\Commands;

use App\Models\TripLog;
use App\Services\PrivateTripProofStorage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Throwable;

final class ImportPrivateTripProofs extends Command
{
    protected $signature = 'fleet:import-private-trip-proofs {--apply : Copy files and switch references after verification}';

    protected $description = 'Check and optionally copy retained local integration proofs into Fleet’s database';

    public function handle(PrivateTripProofStorage $proofs): int
    {
        if (! Schema::hasTable('private_trip_proofs')) {
            $this->error('Apply the private trip proofs migration first.');

            return self::FAILURE;
        }
        $apply = $this->option('apply');
        $successful = $failed = 0;
        $disk = Storage::disk('local');
        $query = TripLog::query()->useWritePdo()->where(function ($query): void {
            foreach (PrivateTripProofStorage::FIELDS as $field) {
                $query->orWhere($field, 'like', 'log1-trip-logs/%')->orWhere($field, 'like', 'log2-trip-logs/%');
            }
        });
        foreach ($query->lazyById(100) as $candidate) {
            try {
                $count = DB::transaction(function () use ($candidate, $disk, $apply, $proofs): int {
                    $log = TripLog::lockForUpdate()->findOrFail($candidate->id);
                    $updates = [];
                    foreach (PrivateTripProofStorage::FIELDS as $field) {
                        $path = $log->{$field};
                        if (! is_string($path) || ! preg_match('/\Alog[12]-trip-logs\//', $path)) {
                            continue;
                        }
                        if (! PrivateTripProofStorage::isPrivate($path) || ! $disk->exists($path)
                            || $disk->size($path) > PrivateTripProofStorage::LEGACY_MAX_KIB * 1024) {
                            throw new \RuntimeException('A retained proof is missing or invalid.');
                        }
                        $bytes = $disk->get($path);
                        if ($apply) {
                            $updates[$field] = $proofs->store($path, $bytes, PrivateTripProofStorage::LEGACY_MAX_KIB);
                        } else {
                            PrivateTripProofStorage::imageMime($bytes);
                            $updates[$field] = $path;
                        }
                    }
                    if ($apply) {
                        $log->update($updates);
                    }

                    return count($updates);
                });
                $successful += $count;
            } catch (Throwable) {
                $failed++;
                $this->warn('Could not verify or migrate trip log '.$candidate->id.'.');
            }
        }
        $this->line(($apply ? 'Copied' : 'Verified')." {$successful} proofs. Trip logs requiring attention: {$failed}.");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
