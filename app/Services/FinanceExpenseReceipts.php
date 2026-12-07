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

    public const INLINE_MAX_BYTES = 5_242_880;

    public const INLINE_BASE64_MAX_BYTES = 6_990_508;

    private const FORMATS = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'pdf' => 'application/pdf'];

    public function __construct(private readonly DatabaseFinanceExpenseReceiptStorage $database) {}

    public static function inlineEnabled(): bool
    {
        return config('finance_expenses.inline_receipts_enabled') === true;
    }

    public static function uploadMaxBytes(): int
    {
        return self::inlineEnabled() ? self::INLINE_MAX_BYTES : (config('finance_expenses.receipt_storage_driver') === 'database'
            ? self::PROVIDER_MAX_BYTES : self::MAX_BYTES);
    }

    public function capstoneEnabled(): bool
    {
        if (! self::inlineEnabled()) {
            return false;
        }

        return match (config('finance_expenses.capstone_document_policy')) {
            'synthetic' => app()->environment(['local', 'testing']),
            'organization_authorized' => app()->isProduction(),
            default => false,
        };
    }

    public function inlineReady(): bool
    {
        return self::inlineEnabled() && config('finance_expenses.readiness_verified') === true
            && config('finance_expenses.receipt_storage_driver') === 'database' && $this->storageReady()
            && ($this->capstoneEnabled() || $this->scannerReady());
    }

    public function preparationReady(): bool
    {
        return self::inlineEnabled() ? $this->inlineReady()
            : (! app()->isProduction() || ($this->storageReady() && $this->scannerReady()));
    }

    public function documentAccepted(FinanceExpenseEvidenceVersion $version): bool
    {
        return $version->scan_state === 'clean' || ($version->scan_state === 'unscanned' && $this->inlineReady()
            && $this->capstoneEnabled() && ($version->details['capstone_policy_acknowledged'] ?? false) === true);
    }

    public function store(#[SensitiveParameter] UploadedFile $file): array
    {
        if (config('finance_expenses.receipt_storage_driver') !== 'local') {
            throw new RuntimeException('A database receipt requires an evidence version.');
        }

        return $this->stage($file)['metadata'];
    }

    /** @return array{metadata: array, bytes: ?string} */
    public function stage(#[SensitiveParameter] UploadedFile $file): array
    {
        $database = config('finance_expenses.receipt_storage_driver') === 'database';
        if (! in_array(config('finance_expenses.receipt_storage_driver'), ['local', 'database'], true)
            || ($database && ! $this->storageReady()) || (self::inlineEnabled() && ! $this->inlineReady())) {
            throw new RuntimeException('Private receipt storage is unavailable.');
        }
        $extension = strtolower($file->getClientOriginalExtension());
        $originalPath = $file->getClientOriginalPath();
        $size = $file->getSize();
        if (! $file->isValid()
            || preg_match('~[/\\\\\x00-\x1f]~', $originalPath)
            || ! is_int($size) || $size < 1 || $size > self::uploadMaxBytes()
            || ! isset(self::FORMATS[$extension])) {
            $this->invalid($database);
        }

        $bytes = $file->get();
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        if (strlen($bytes) !== $size || $mime !== self::FORMATS[$extension]
            || preg_match('/<\?(?:php\b|=)/i', $bytes)
            || ! $this->validStructure($bytes, $mime)) {
            $this->invalid($database);
        }

        $scanState = 'unscanned';
        if (! $this->capstoneEnabled()) {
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
        }

        $path = ($database ? 'db/' : '').Str::uuid().'.'.($extension === 'jpeg' ? 'jpg' : $extension);
        $digest = hash('sha256', $bytes);
        $metadata = [
            'receipt_path' => $path, 'receipt_sha256' => $digest, 'receipt_mime' => $mime,
            'receipt_size' => $size, 'scan_state' => $scanState,
        ];
        if ($database) {
            return ['metadata' => $metadata, 'bytes' => $bytes];
        }

        try {
            if (! $this->disk()->put($path, $bytes, ['visibility' => 'private'])
                || ! hash_equals($digest, hash('sha256', $this->disk()->get($path) ?? ''))) {
                throw new RuntimeException('Receipt storage failed.');
            }
        } catch (Throwable) {
            $this->discard($path);
            throw new RuntimeException('Receipt storage is unavailable.');
        }

        return ['metadata' => $metadata, 'bytes' => null];
    }

    public function persistDatabaseUpload(FinanceExpenseEvidenceVersion $version, #[SensitiveParameter] string $bytes): void
    {
        $this->database->write($version, $bytes);
    }

    public function storageReady(): bool
    {
        if (app()->isProduction() && config('finance_expenses.readiness_verified') !== true) {
            return false;
        }

        return match (config('finance_expenses.receipt_storage_driver')) {
            'database' => $this->database->ready(),
            'local' => $this->localStorageReady(),
            default => false,
        };
    }

    private function localStorageReady(): bool
    {
        if (! app()->isProduction()) {
            return true;
        }

        $root = realpath((string) config('filesystems.disks.finance_receipts.root'));
        $public = realpath(public_path());

        return $root !== false && $public !== false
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
        $database = config('finance_expenses.receipt_storage_driver') === 'database';
        $providerLimit = self::inlineEnabled() ? self::INLINE_MAX_BYTES : self::PROVIDER_MAX_BYTES;
        $scannerRequired = ! ($database && $this->capstoneEnabled() && config('finance_expenses.readiness_verified') === true);
        if (! $this->documentAccepted($version) || ($scannerRequired && ! $this->scannerReady()) || ! $this->storageReady()
            || str_starts_with($version->receipt_path, 'db/') !== $database
            || ! preg_match('~\A(?:db/)?[0-9a-f-]{36}\.(?:jpg|png|pdf)\z~', $version->receipt_path)
            || ! preg_match('/\A[0-9a-f]{64}\z/', $version->receipt_sha256)
            || $version->receipt_size < 1 || $version->receipt_size > ($provider ? $providerLimit : self::MAX_BYTES)
            || (self::FORMATS[pathinfo($version->receipt_path, PATHINFO_EXTENSION)] ?? null) !== $version->receipt_mime) {
            return null;
        }

        try {
            $bytes = $database ? $this->database->read($version) : $this->readLocal($version);
        } catch (Throwable) {
            return null;
        }

        return is_string($bytes) && strlen($bytes) === $version->receipt_size
            && hash_equals($version->receipt_sha256, hash('sha256', $bytes)) ? $bytes : null;
    }

    private function readLocal(FinanceExpenseEvidenceVersion $version): ?string
    {
        $stream = $this->disk()->readStream($version->receipt_path);
        if (! is_resource($stream)) {
            return null;
        }

        try {
            $bytes = stream_get_contents($stream, $version->receipt_size + 1);

            return $bytes === false ? null : $bytes;
        } finally {
            fclose($stream);
        }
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

    private function invalid(bool $database): never
    {
        throw ValidationException::withMessages([
            'receipt' => self::inlineEnabled() ? 'Upload a valid JPG, PNG, or PDF up to 5 MiB (5,242,880 bytes).' : ($database
                ? 'Upload a valid JPG, PNG, or PDF up to 10,000,000 bytes.'
                : 'Upload a valid JPG, PNG, or PDF up to 10 MiB.'),
        ]);
    }

    private function validStructure(#[SensitiveParameter] string $bytes, string $mime): bool
    {
        if ($mime === 'application/pdf') {
            return preg_match('/\A%PDF-(?:1\.[0-7]|2\.0)(?:\r\n|\r|\n)/', $bytes) === 1
                && str_ends_with(rtrim($bytes), '%%EOF')
                && ! preg_match('~/(?:JavaScript|JS|Launch|EmbeddedFile|RichMedia|SubmitForm|XFA|OpenAction|AA)\b~', $bytes);
        }

        $image = @getimagesizefromstring($bytes);

        return $image !== false && $image['mime'] === $mime && $image[0] > 0 && $image[1] > 0
            && $image[0] <= 12_000 && $image[1] <= 12_000 && $image[0] * $image[1] <= 40_000_000
            && match ($mime) {
                'image/jpeg' => str_ends_with($bytes, "\xff\xd9"),
                'image/png' => str_ends_with($bytes, "\x00\x00\x00\x00IEND\xae\x42\x60\x82"),
                default => false,
            };
    }
}
