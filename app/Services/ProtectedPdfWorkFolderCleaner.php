<?php

namespace App\Services;

use InvalidArgumentException;

/**
 * Removes per-request protected PDF folders that a killed or timed-out worker left behind.
 *
 * Only the configured work path is scanned, one level deep, and only folders named like
 * ProtectedPdfEncryptionService request folders are considered. A folder is removed only when:
 * - its newest entry is older than the expiry, and
 * - no export holds its lock file.
 *
 * Links and junctions are never followed: a folder whose resolved path is not its own path is
 * refused, and so is any folder holding anything other than regular files. The work path's
 * other contents (such as the dompdf font cache) are never touched.
 */
class ProtectedPdfWorkFolderCleaner
{
    public const REQUEST_FOLDER_PATTERN = '/^[A-Za-z0-9]{32}$/';

    public const LOCK_FILE = '.lock';

    private const RUN_LOCK_FILE = '.prune.lock';

    /**
     * The shortest expiry allowed: longer than an export's three qpdf steps at their timeout,
     * plus a margin, and never under 10 minutes.
     */
    public function minimumExpiryMinutes(): int
    {
        $timeoutSeconds = (int) config('secure_exports.protected_pdf.timeout_seconds', 60);

        return max(10, (int) ceil(($timeoutSeconds * 3) / 60) + 5);
    }

    /**
     * @return array{result: string, removed: int, removable: int, active: int, recent: int, refused: int, failed: int}
     */
    public function prune(int $olderThanMinutes, bool $dryRun = false): array
    {
        if ($olderThanMinutes < $this->minimumExpiryMinutes()) {
            throw new InvalidArgumentException("The expiry must be at least {$this->minimumExpiryMinutes()} minutes.");
        }

        $summary = ['result' => 'complete', 'removed' => 0, 'removable' => 0, 'active' => 0, 'recent' => 0, 'refused' => 0, 'failed' => 0];
        $base = rtrim((string) config('secure_exports.protected_pdf.work_path'), '/\\');

        if ($base === '' || ! is_dir($base)) {
            return [...$summary, 'result' => 'no_work_path'];
        }

        if (is_link($base) || ! $this->isOwnPath($base)) {
            return [...$summary, 'result' => 'unsafe_work_path'];
        }

        $runLockPath = $base.DIRECTORY_SEPARATOR.self::RUN_LOCK_FILE;
        $runLock = @fopen($runLockPath, 'c');

        if ($runLock === false) {
            return [...$summary, 'result' => 'unsafe_work_path'];
        }

        @chmod($runLockPath, 0600);

        if (! flock($runLock, LOCK_EX | LOCK_NB)) {
            fclose($runLock);

            return [...$summary, 'result' => 'already_running'];
        }

        try {
            $cutoff = now()->getTimestamp() - ($olderThanMinutes * 60);

            foreach (scandir($base) ?: [] as $name) {
                if (preg_match(self::REQUEST_FOLDER_PATTERN, $name) !== 1) {
                    continue;
                }

                $summary[$this->pruneFolder($base.DIRECTORY_SEPARATOR.$name, $cutoff, $dryRun)]++;
            }
        } finally {
            flock($runLock, LOCK_UN);
            fclose($runLock);
        }

        return $summary;
    }

    /**
     * @return 'removed'|'removable'|'active'|'recent'|'refused'|'failed'
     */
    private function pruneFolder(string $folder, int $cutoff, bool $dryRun): string
    {
        clearstatcache(true);

        if (is_link($folder) || ! is_dir($folder) || ! $this->isOwnPath($folder)) {
            return 'refused';
        }

        $entries = array_values(array_diff(scandir($folder) ?: [], ['.', '..']));
        $newest = filemtime($folder) ?: PHP_INT_MAX;

        foreach ($entries as $entry) {
            $path = $folder.DIRECTORY_SEPARATOR.$entry;

            if (is_link($path) || ! is_file($path) || ! $this->isOwnPath($path)) {
                return 'refused';
            }

            $newest = max($newest, filemtime($path) ?: PHP_INT_MAX);
        }

        if ($newest > $cutoff) {
            return 'recent';
        }

        $lockPath = $folder.DIRECTORY_SEPARATOR.self::LOCK_FILE;
        $lock = in_array(self::LOCK_FILE, $entries, true) ? @fopen($lockPath, 'r+') : null;

        if ($lock === false) {
            return 'active';
        }

        if ($lock !== null && ! flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);

            return 'active';
        }

        try {
            if ($dryRun) {
                return 'removable';
            }

            foreach ($entries as $entry) {
                if ($entry !== self::LOCK_FILE && ! @unlink($folder.DIRECTORY_SEPARATOR.$entry)) {
                    return 'failed';
                }
            }
        } finally {
            if ($lock !== null) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }

        if ($lock !== null && ! @unlink($lockPath)) {
            return 'failed';
        }

        return @rmdir($folder) ? 'removed' : 'failed';
    }

    /** A link or junction resolves somewhere else, so its resolved path differs from its own. */
    private function isOwnPath(string $path): bool
    {
        $resolved = realpath($path);

        return $resolved !== false && $this->normalize($resolved) === $this->normalize($path);
    }

    private function normalize(string $path): string
    {
        $path = rtrim(str_replace('\\', '/', $path), '/');

        return DIRECTORY_SEPARATOR === '\\' ? strtolower($path) : $path;
    }
}
