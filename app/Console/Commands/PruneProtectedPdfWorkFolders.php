<?php

namespace App\Console\Commands;

use App\Services\ProtectedPdfWorkFolderCleaner;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * Removes protected PDF request folders left behind by a killed or timed-out export worker.
 * Each server keeps its own local work path, so the job runs on every server; concurrent runs
 * on one server are serialized by a lock file inside the work path. Only counts are reported.
 */
#[Signature('fleet:secure-pdf:prune-orphans
    {--older-than= : Minutes since the folder last changed (default from config, never below the safe minimum)}
    {--dry-run : Report what would be removed without deleting anything}')]
#[Description('Remove abandoned password-protected PDF work folders that no running export is using')]
class PruneProtectedPdfWorkFolders extends Command
{
    public function handle(ProtectedPdfWorkFolderCleaner $cleaner): int
    {
        $olderThan = $this->option('older-than') ?? config('secure_exports.protected_pdf.orphan_after_minutes', 60);

        if (filter_var($olderThan, FILTER_VALIDATE_INT) === false) {
            $this->error('The --older-than option must be a whole number of minutes.');

            return self::INVALID;
        }

        try {
            $summary = $cleaner->prune((int) $olderThan, (bool) $this->option('dry-run'));
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::INVALID;
        }

        if ($summary['refused'] > 0 || $summary['failed'] > 0 || $summary['result'] === 'unsafe_work_path') {
            Log::warning('Protected PDF work folder cleanup skipped unsafe or undeletable entries.', $summary);
        }

        $this->line(json_encode($summary, JSON_THROW_ON_ERROR));

        return $summary['result'] === 'unsafe_work_path' || $summary['failed'] > 0
            ? self::FAILURE
            : self::SUCCESS;
    }
}
