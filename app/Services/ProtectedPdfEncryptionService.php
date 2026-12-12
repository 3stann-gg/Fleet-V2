<?php

namespace App\Services;

use App\Exceptions\ProtectedPdfUnavailableException;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Throwable;

/**
 * Encrypts a PDF with qpdf using AES-256 (PDF 2.0, revision 6) and verifies the
 * written file before returning it. Passwords reach qpdf only through its standard
 * input as an "@-" argument file, never the command line, and the plaintext copy
 * lives only in a private per-request folder that is removed before returning.
 * Any failure throws; there is no unencrypted or weaker fallback.
 *
 * The folder's lock file stays locked while the export runs, so the orphan cleanup
 * (ProtectedPdfWorkFolderCleaner) never removes a running export's files. A shutdown
 * callback removes the folder when a fatal error, such as the PHP time limit, skips
 * the finally block.
 */
class ProtectedPdfEncryptionService
{
    public function encrypt(string $pdf, string $userPassword): string
    {
        if (! str_starts_with($pdf, '%PDF-')) {
            $this->fail('source_document');
        }

        if ($userPassword === '' || preg_match('/[\x00-\x1F\x7F]/', $userPassword) === 1) {
            $this->fail('password_format');
        }

        $workDirectory = $this->createWorkDirectory();
        $lock = $this->lockWorkDirectory($workDirectory);
        $removed = false;
        $remove = function () use (&$removed, $lock, $workDirectory): void {
            if ($removed) {
                return;
            }

            $removed = true;
            flock($lock, LOCK_UN);
            fclose($lock);
            File::deleteDirectory($workDirectory);
        };
        register_shutdown_function($remove);

        try {
            $source = $workDirectory.DIRECTORY_SEPARATOR.'source.pdf';
            $protected = $workDirectory.DIRECTORY_SEPARATOR.'protected.pdf';

            if (File::put($source, $pdf) !== strlen($pdf)) {
                $this->fail('write_source');
            }
            @chmod($source, 0600);

            // A random owner password nobody holds, so the permissions cannot be lifted.
            $this->runQpdf('encrypt', [
                '--encrypt',
                '--user-password='.$userPassword,
                '--owner-password='.bin2hex(random_bytes(32)),
                '--bits=256',
                '--',
                $source,
                $protected,
            ]);
            @chmod($protected, 0600);

            $this->assertProtected($protected, $userPassword);

            $encrypted = File::exists($protected) ? File::get($protected) : '';

            if (! str_starts_with($encrypted, '%PDF-')) {
                $this->fail('read_output');
            }

            return $encrypted;
        } finally {
            $remove();
        }
    }

    /**
     * The file must refuse to open without a password, open with exactly the chosen
     * password, pass qpdf's structural check, and use AES-256 (R6) for its streams,
     * strings and embedded files.
     */
    private function assertProtected(string $protected, string $userPassword): void
    {
        $this->runQpdf('requires_password', ['--requires-password', $protected]);

        $details = $this->runQpdf('verify', [
            '--check',
            '--password='.$userPassword,
            $protected,
        ])->output();

        foreach ([
            '/^R = 6\r?$/m',
            '/^Supplied password is user password\r?$/m',
            '/^stream encryption method: AESv3\r?$/m',
            '/^string encryption method: AESv3\r?$/m',
            '/^file encryption method: AESv3\r?$/m',
        ] as $requirement) {
            if (preg_match($requirement, $details) !== 1) {
                $this->fail('verify_encryption');
            }
        }
    }

    /**
     * @param  list<string>  $arguments
     */
    private function runQpdf(string $stage, array $arguments): ProcessResult
    {
        foreach ($arguments as $argument) {
            if (preg_match('/[\r\n\x00]/', $argument) === 1) {
                $this->fail($stage.'_argument');
            }
        }

        try {
            $result = Process::timeout((int) config('secure_exports.protected_pdf.timeout_seconds', 60))
                ->input(implode("\n", $arguments)."\n")
                ->run([(string) config('secure_exports.protected_pdf.qpdf_binary', 'qpdf'), '@-']);
        } catch (Throwable) {
            $this->fail($stage.'_start');
        }

        if ($result->exitCode() !== 0) {
            $this->fail($stage, $result->exitCode());
        }

        return $result;
    }

    private function createWorkDirectory(): string
    {
        $base = (string) config('secure_exports.protected_pdf.work_path');

        $directory = $base.DIRECTORY_SEPARATOR.Str::random(32);

        try {
            // Concurrent requests may create the shared base folder at the same moment.
            $created = (File::isDirectory($base) || File::makeDirectory($base, 0700, true, true) || File::isDirectory($base))
                && File::makeDirectory($directory, 0700);
        } catch (Throwable) {
            $created = false;
        }

        if (! $created) {
            $this->fail('work_directory');
        }

        return $directory;
    }

    /**
     * Holds an exclusive lock for the whole export. The operating system releases it if the
     * worker dies, which is how the cleanup tells an abandoned folder from a running one.
     *
     * @return resource
     */
    private function lockWorkDirectory(string $directory)
    {
        $path = $directory.DIRECTORY_SEPARATOR.ProtectedPdfWorkFolderCleaner::LOCK_FILE;
        // "e" (close-on-exec): qpdf must not inherit the lock, or an orphaned qpdf would keep
        // the folder locked after its worker died and cleanup could never remove the source.
        $lock = @fopen($path, 'xe');

        if ($lock === false || ! flock($lock, LOCK_EX | LOCK_NB)) {
            File::deleteDirectory($directory);
            $this->fail('work_directory_lock');
        }

        @chmod($path, 0600);

        return $lock;
    }

    /**
     * Logs only the failed step and exit code: qpdf output can echo its arguments.
     */
    private function fail(string $stage, ?int $exitCode = null): never
    {
        Log::warning('Protected PDF encryption failed.', [
            'stage' => $stage,
            'exit_code' => $exitCode,
        ]);

        throw new ProtectedPdfUnavailableException($stage);
    }
}
