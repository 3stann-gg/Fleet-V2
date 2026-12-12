<?php

use App\Exceptions\ProtectedPdfUnavailableException;
use App\Services\ProtectedPdfEncryptionService;
use App\Services\ProtectedPdfWorkFolderCleaner;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

/** Creates a request folder like the encryption service does, with a released lock file. */
function ppwRequestFolder(string $base, array $files = ['source.pdf' => '%PDF-1.4 plaintext', '.lock' => '']): string
{
    $folder = $base.DIRECTORY_SEPARATOR.Str::random(32);
    File::makeDirectory($folder, 0700, true);

    foreach ($files as $name => $contents) {
        File::put($folder.DIRECTORY_SEPARATOR.$name, $contents);
    }

    return $folder;
}

/** @return array<string, mixed> */
function ppwRun(array $options = []): array
{
    Artisan::call('fleet:secure-pdf:prune-orphans', $options);

    return json_decode(trim(Artisan::output()), true) ?? ['output' => Artisan::output()];
}

beforeEach(function () {
    $this->base = storage_path('framework/testing/secure-pdf-cleanup-'.bin2hex(random_bytes(6)));
    $this->outside = storage_path('framework/testing/secure-pdf-outside-'.bin2hex(random_bytes(6)));
    File::makeDirectory($this->base, 0700, true);
    config(['secure_exports.protected_pdf.work_path' => $this->base]);
});

afterEach(function () {
    // Remove links and junctions themselves first, so deleting the base never follows them.
    foreach (array_diff(scandir($this->base) ?: [], ['.', '..']) as $name) {
        $path = $this->base.DIRECTORY_SEPARATOR.$name;

        if (is_link($path) || (! is_dir($path) && ! is_file($path))) {
            @rmdir($path) || @unlink($path);
        }
    }
    File::deleteDirectory($this->base);
    File::deleteDirectory($this->outside);
});

it('removes an abandoned folder but keeps running exports and other work files', function () {
    $fontCache = $this->base.DIRECTORY_SEPARATOR.'DejaVuSans.ufm.json';
    File::put($fontCache, '{}');
    File::makeDirectory($this->base.DIRECTORY_SEPARATOR.'not-a-request-folder');
    $abandoned = ppwRequestFolder($this->base);
    $withoutLock = ppwRequestFolder($this->base, ['protected.pdf' => '%PDF-2.0']);
    $running = ppwRequestFolder($this->base);
    $lock = fopen($running.DIRECTORY_SEPARATOR.'.lock', 'r+');
    expect(flock($lock, LOCK_EX | LOCK_NB))->toBeTrue();

    $this->travel(2)->hours();

    expect(ppwRun())->toMatchArray(['result' => 'complete', 'removed' => 2, 'active' => 1, 'recent' => 0, 'refused' => 0, 'failed' => 0]);

    flock($lock, LOCK_UN);
    fclose($lock);

    expect(File::exists($abandoned))->toBeFalse()
        ->and(File::exists($withoutLock))->toBeFalse()
        ->and(File::exists($running.DIRECTORY_SEPARATOR.'source.pdf'))->toBeTrue()
        ->and(File::exists($fontCache))->toBeTrue()
        ->and(File::isDirectory($this->base.DIRECTORY_SEPARATOR.'not-a-request-folder'))->toBeTrue();
});

it('keeps a folder that changed within the expiry even when it is unlocked', function () {
    $recent = ppwRequestFolder($this->base);
    $this->travel(59)->minutes();

    expect(ppwRun())->toMatchArray(['recent' => 1, 'removed' => 0])
        ->and(File::exists($recent.DIRECTORY_SEPARATOR.'source.pdf'))->toBeTrue();
});

it('removes a folder whose worker died once the operating system has released its lock', function () {
    $folder = ppwRequestFolder($this->base);
    $lock = fopen($folder.DIRECTORY_SEPARATOR.'.lock', 'r+');
    flock($lock, LOCK_EX);
    $this->travel(2)->hours();

    expect(ppwRun())->toMatchArray(['active' => 1, 'removed' => 0]);

    // Closing the handle is what the operating system does for a killed process.
    fclose($lock);

    expect(ppwRun())->toMatchArray(['active' => 0, 'removed' => 1])
        ->and(File::exists($folder))->toBeFalse();
});

it('reports without deleting on a dry run', function () {
    $folder = ppwRequestFolder($this->base);
    $this->travel(2)->hours();

    expect(ppwRun(['--dry-run' => true]))->toMatchArray(['removable' => 1, 'removed' => 0])
        ->and(File::exists($folder.DIRECTORY_SEPARATOR.'source.pdf'))->toBeTrue();
});

it('refuses folders holding anything other than regular files', function () {
    $folder = ppwRequestFolder($this->base);
    File::makeDirectory($folder.DIRECTORY_SEPARATOR.'nested');
    File::put($folder.DIRECTORY_SEPARATOR.'nested'.DIRECTORY_SEPARATOR.'keep.txt', 'keep');
    $this->travel(2)->hours();

    expect(ppwRun())->toMatchArray(['refused' => 1, 'removed' => 0])
        ->and(File::exists($folder.DIRECTORY_SEPARATOR.'nested'.DIRECTORY_SEPARATOR.'keep.txt'))->toBeTrue()
        ->and(File::exists($folder.DIRECTORY_SEPARATOR.'source.pdf'))->toBeTrue();
});

it('never follows a symbolic link or junction out of the work path', function (string $kind) {
    File::makeDirectory($this->outside, 0700, true);
    File::put($this->outside.DIRECTORY_SEPARATOR.'source.pdf', 'outside data');
    $link = $this->base.DIRECTORY_SEPARATOR.Str::random(32);

    $created = $kind === 'junction'
        ? (PHP_OS_FAMILY === 'Windows' && Process::run(['cmd', '/c', 'mklink', '/J', str_replace('/', '\\', $link), str_replace('/', '\\', $this->outside)])->successful())
        : @symlink($this->outside, $link);

    if (! $created) {
        $this->markTestSkipped("This system cannot create a {$kind} without extra privileges.");
    }

    $this->travel(2)->hours();

    expect(ppwRun())->toMatchArray(['refused' => 1, 'removed' => 0])
        ->and(File::get($this->outside.DIRECTORY_SEPARATOR.'source.pdf'))->toBe('outside data');
})->with(['symbolic link', 'junction']);

it('refuses a file inside a request folder that links elsewhere', function () {
    File::makeDirectory($this->outside, 0700, true);
    File::put($this->outside.DIRECTORY_SEPARATOR.'target.pdf', 'outside data');
    $folder = ppwRequestFolder($this->base);

    if (! @symlink($this->outside.DIRECTORY_SEPARATOR.'target.pdf', $folder.DIRECTORY_SEPARATOR.'protected.pdf')) {
        $this->markTestSkipped('This system cannot create a symbolic link without extra privileges.');
    }

    $this->travel(2)->hours();

    expect(ppwRun())->toMatchArray(['refused' => 1, 'removed' => 0])
        ->and(File::get($this->outside.DIRECTORY_SEPARATOR.'target.pdf'))->toBe('outside data');
});

it('refuses a work path that is itself a link', function () {
    File::makeDirectory($this->outside, 0700, true);
    $orphan = ppwRequestFolder($this->outside);
    $linkedBase = $this->base.DIRECTORY_SEPARATOR.'linked-base';

    if (! @symlink($this->outside, $linkedBase)) {
        $this->markTestSkipped('This system cannot create a symbolic link without extra privileges.');
    }

    config(['secure_exports.protected_pdf.work_path' => $linkedBase]);
    $this->travel(2)->hours();

    expect(Artisan::call('fleet:secure-pdf:prune-orphans'))->toBe(1)
        ->and(json_decode(trim(Artisan::output()), true))->toMatchArray(['result' => 'unsafe_work_path'])
        ->and(File::exists($orphan.DIRECTORY_SEPARATOR.'source.pdf'))->toBeTrue();
});

it('refuses an expiry shorter than an export can run', function () {
    config(['secure_exports.protected_pdf.timeout_seconds' => 600]);
    $folder = ppwRequestFolder($this->base);
    $this->travel(2)->hours();

    expect(app(ProtectedPdfWorkFolderCleaner::class)->minimumExpiryMinutes())->toBe(35)
        ->and(Artisan::call('fleet:secure-pdf:prune-orphans', ['--older-than' => 34]))->toBe(2)
        ->and(Artisan::call('fleet:secure-pdf:prune-orphans', ['--older-than' => 'soon']))->toBe(2)
        ->and(File::exists($folder.DIRECTORY_SEPARATOR.'source.pdf'))->toBeTrue();
});

it('skips the run when another cleanup on this server is still working', function () {
    $folder = ppwRequestFolder($this->base);
    $runLock = fopen($this->base.DIRECTORY_SEPARATOR.'.prune.lock', 'c');
    flock($runLock, LOCK_EX);
    $this->travel(2)->hours();

    expect(ppwRun())->toMatchArray(['result' => 'already_running', 'removed' => 0])
        ->and(File::exists($folder))->toBeTrue();

    fclose($runLock);
});

it('does nothing when the work path does not exist yet', function () {
    config(['secure_exports.protected_pdf.work_path' => $this->base.DIRECTORY_SEPARATOR.'missing']);

    expect(Artisan::call('fleet:secure-pdf:prune-orphans'))->toBe(0)
        ->and(json_decode(trim(Artisan::output()), true))->toMatchArray(['result' => 'no_work_path']);
});

it('keeps its folder locked while qpdf runs and removes it afterwards', function (int $encryptExit) {
    $lockHeldDuringQpdf = [];

    Process::fake(function (PendingProcess $process) use (&$lockHeldDuringQpdf, $encryptExit) {
        $arguments = explode("\n", rtrim((string) $process->input, "\n"));
        $folders = File::directories($this->base);
        $probe = fopen($folders[0].DIRECTORY_SEPARATOR.'.lock', 'r+');
        $lockHeldDuringQpdf[] = ! flock($probe, LOCK_EX | LOCK_NB);
        fclose($probe);

        if (in_array('--encrypt', $arguments, true)) {
            if ($encryptExit === 0) {
                File::put(end($arguments), '%PDF-2.0 encrypted');
            }

            return Process::result(exitCode: $encryptExit);
        }

        return in_array('--requires-password', $arguments, true)
            ? Process::result()
            : Process::result(output: "R = 6\nSupplied password is user password\nstream encryption method: AESv3\nstring encryption method: AESv3\nfile encryption method: AESv3\n");
    });

    try {
        app(ProtectedPdfEncryptionService::class)->encrypt('%PDF-1.4 plaintext', 'file-password-123');
    } catch (ProtectedPdfUnavailableException) {
        expect($encryptExit)->not->toBe(0);
    }

    expect($lockHeldDuringQpdf)->not->toBeEmpty()->each->toBeTrue()
        ->and(File::directories($this->base))->toBe([]);
})->with(['success' => 0, 'qpdf failure' => 2]);

it('does not hand its lock to qpdf, so an orphaned qpdf cannot keep a folder locked', function () {
    File::makeDirectory($this->outside, 0700, true);
    $report = $this->outside.'/lock-descriptors.txt';
    $qpdf = $this->outside.'/qpdf-probe';
    File::put($qpdf, "#!/bin/sh\nn=0\nfor fd in /proc/\$\$/fd/*; do case \"\$(readlink \"\$fd\")\" in */.lock) n=\$((n+1));; esac; done\necho \"\$n\" >> '{$report}'\nexit 2\n");
    chmod($qpdf, 0700);
    config(['secure_exports.protected_pdf.qpdf_binary' => $qpdf]);

    expect(fn () => app(ProtectedPdfEncryptionService::class)->encrypt('%PDF-1.4 plaintext', 'file-password-123'))
        ->toThrow(ProtectedPdfUnavailableException::class)
        ->and(file($report, FILE_IGNORE_NEW_LINES))->toBe(['0'])
        ->and(File::directories($this->base))->toBe([]);
})->skip(! is_dir('/proc/self/fd'), 'Needs /proc to inspect the descriptors a child process inherits.');

it('creates private request folders and files on systems with POSIX permissions', function () {
    $modes = [];

    Process::fake(function (PendingProcess $process) use (&$modes) {
        $folder = File::directories($this->base)[0];
        $modes = [
            'base' => fileperms($this->base) & 0777,
            'folder' => fileperms($folder) & 0777,
            'lock' => fileperms($folder.DIRECTORY_SEPARATOR.'.lock') & 0777,
            'source' => fileperms($folder.DIRECTORY_SEPARATOR.'source.pdf') & 0777,
        ];

        return Process::result(exitCode: 2);
    });

    expect(fn () => app(ProtectedPdfEncryptionService::class)->encrypt('%PDF-1.4 plaintext', 'file-password-123'))
        ->toThrow(ProtectedPdfUnavailableException::class)
        ->and($modes)->toBe(['base' => 0700, 'folder' => 0700, 'lock' => 0600, 'source' => 0600]);
})->skip(PHP_OS_FAMILY === 'Windows', 'Windows does not apply POSIX permission bits.');

it('schedules the cleanup hourly on every server', function () {
    $event = collect(app(Schedule::class)->events())
        ->first(fn ($event) => str_contains((string) $event->command, 'fleet:secure-pdf:prune-orphans'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('17 * * * *')
        ->and($event->onOneServer)->toBeFalse();
});
