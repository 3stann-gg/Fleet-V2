<?php

namespace App\Services;

use App\Models\FinanceExpenseEvidenceVersion;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use SensitiveParameter;
use Throwable;

final class FinanceExpenseReceipts
{
    public const MAX_BYTES = 10 * 1024 * 1024;

    public const PROVIDER_MAX_BYTES = 10_000_000;

    private const FORMATS = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'pdf' => 'application/pdf'];

    public function store(#[SensitiveParameter] UploadedFile $file): array
    {
        $extension = strtolower($file->getClientOriginalExtension());
        $originalPath = $file->getClientOriginalPath();
        $size = $file->getSize();
        if (! $file->isValid()
            || preg_match('~[/\\\\\x00-\x1f]~', $originalPath)
            || ! is_int($size) || $size < 1 || $size > self::MAX_BYTES
            || ! isset(self::FORMATS[$extension])) {
            $this->invalid();
        }

        $bytes = $file->get();
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        if (strlen($bytes) !== $size || $mime !== self::FORMATS[$extension]
            || preg_match('/<\?(?:php\b|=)/i', $bytes)
            || ! $this->validStructure($bytes, $mime)) {
            $this->invalid();
        }

        $scanState = 'quarantined';
        try {
            $scanner = ! app()->isProduction() && app()->bound(FinanceExpenseReceiptScanner::class)
                ? app(FinanceExpenseReceiptScanner::class) : app(ClamAvFinanceExpenseScanner::class);
            if ($scanner->isClean($bytes, $mime)) {
                $scanState = 'clean';
            }
        } catch (Throwable) {
            // A scanner failure leaves the evidence quarantined.
        }

        $path = Str::uuid().'.'.($extension === 'jpeg' ? 'jpg' : $extension);
        $digest = hash('sha256', $bytes);
        try {
            if (! $this->disk()->put($path, $bytes, ['visibility' => 'private'])
                || ! hash_equals($digest, hash('sha256', $this->disk()->get($path) ?? ''))) {
                throw new RuntimeException('Receipt storage failed.');
            }
        } catch (Throwable) {
            $this->discard($path);
            throw new RuntimeException('Receipt storage is unavailable.');
        }

        return [
            'receipt_path' => $path, 'receipt_sha256' => $digest, 'receipt_mime' => $mime,
            'receipt_size' => $size, 'scan_state' => $scanState,
        ];
    }

    public function storageReady(): bool
    {
        if (! app()->isProduction()) {
            return true;
        }

        $root = realpath((string) config('filesystems.disks.finance_receipts.root'));
        $public = realpath(public_path());

        return config('finance_expenses.readiness_verified') === true && $root !== false && $public !== false
            && $root !== $public && ! str_starts_with($root, $public.DIRECTORY_SEPARATOR)
            && is_dir($root) && is_readable($root) && is_writable($root);
    }

    public function scannerReady(): bool
    {
        if (! app()->isProduction() && app()->bound(FinanceExpenseReceiptScanner::class)) {
            return true;
        }

        return once(fn (): bool => app(ClamAvFinanceExpenseScanner::class)->ready());
    }

    public function verifiedBytes(FinanceExpenseEvidenceVersion $version, bool $provider = false): ?string
    {
        if ($version->scan_state !== 'clean' || ! $this->scannerReady() || ! $this->storageReady()
            || ! preg_match('/\A[0-9a-f-]{36}\.(?:jpg|png|pdf)\z/', $version->receipt_path)
            || ! preg_match('/\A[0-9a-f]{64}\z/', $version->receipt_sha256)
            || $version->receipt_size < 1 || $version->receipt_size > ($provider ? self::PROVIDER_MAX_BYTES : self::MAX_BYTES)
            || (self::FORMATS[pathinfo($version->receipt_path, PATHINFO_EXTENSION)] ?? null) !== $version->receipt_mime) {
            return null;
        }

        try {
            $stream = $this->disk()->readStream($version->receipt_path);
            if (! is_resource($stream)) {
                return null;
            }
            try {
                $bytes = stream_get_contents($stream, $version->receipt_size + 1);
            } finally {
                fclose($stream);
            }
        } catch (Throwable) {
            return null;
        }

        return is_string($bytes) && strlen($bytes) === $version->receipt_size
            && hash_equals($version->receipt_sha256, hash('sha256', $bytes)) ? $bytes : null;
    }

    public function discard(string $path): void
    {
        try {
            if ($this->disk()->delete($path)) {
                return;
            }
        } catch (Throwable) {
            // A failed cleanup leaves a private, unreferenced object for manual recovery.
        }

        logger()->warning('Finance receipt cleanup failed.');
    }

    private function disk(): FilesystemAdapter
    {
        return Storage::disk('finance_receipts');
    }

    private function invalid(): never
    {
        throw ValidationException::withMessages(['receipt' => 'Upload a valid JPG, PNG, or PDF up to 10 MiB.']);
    }

    private function validStructure(#[SensitiveParameter] string $bytes, string $mime): bool
    {
        if ($mime === 'application/pdf') {
            return str_starts_with($bytes, '%PDF-')
                && str_ends_with(rtrim($bytes), '%%EOF')
                && ! preg_match('~/(?:JavaScript|JS|Launch|EmbeddedFile|RichMedia|SubmitForm|XFA|OpenAction|AA)\b~', $bytes);
        }

        return (@getimagesizefromstring($bytes)['mime'] ?? null) === $mime
            && match ($mime) {
                'image/jpeg' => str_ends_with($bytes, "\xff\xd9"),
                'image/png' => str_ends_with($bytes, "\x00\x00\x00\x00IEND\xae\x42\x60\x82"),
                default => false,
            };
    }
}
