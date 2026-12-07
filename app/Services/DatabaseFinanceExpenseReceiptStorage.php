<?php

namespace App\Services;

use App\Models\FinanceExpenseEvidenceVersion;
use Illuminate\Support\Facades\DB;
use PDO;
use RuntimeException;
use SensitiveParameter;
use Throwable;

final class DatabaseFinanceExpenseReceiptStorage
{
    private const TABLE = 'finance_expense_receipt_objects';

    private const CHUNK_BYTES = 1_048_576;

    private const FORMAT = 1;

    private const CIPHER = 'aes-256-gcm';

    private const NONCE_BYTES = 12;

    private const TAG_BYTES = 16;

    public function ready(): bool
    {
        try {
            return $this->key(config('finance_expenses.receipt_key_version')) !== null
                && $this->supportsNativeBinding(DB::connection()->getPdo())
                && DB::connection()->getSchemaBuilder()->hasTable(self::TABLE);
        } catch (Throwable) {
            return false;
        }
    }

    public function write(FinanceExpenseEvidenceVersion $version, #[SensitiveParameter] string $bytes): void
    {
        try {
            $connection = $version->getConnection();
            $keyVersion = config('finance_expenses.receipt_key_version');
            $key = $this->key($keyVersion);
            $size = strlen($bytes);
            $pdo = $connection->getPdo();
            if ($connection->transactionLevel() < 1 || $key === null || ! $this->supportsNativeBinding($pdo)
                || $size < 1 || $size > FinanceExpenseReceipts::PROVIDER_MAX_BYTES || $size !== $version->receipt_size
                || ! hash_equals($version->receipt_sha256, hash('sha256', $bytes))) {
                throw new RuntimeException;
            }

            // Raw PDO keeps encrypted chunks out of Laravel query bindings and diagnostics.
            $insert = $pdo->prepare('insert into '.self::TABLE
                .' (object_id, chunk_index, evidence_version_id, key_version, encryption_format, encrypted_chunk, created_at) values (?, ?, ?, ?, ?, ?, ?)');
            $createdAt = now()->toDateTimeString();
            for ($offset = 0, $index = 0; $offset < $size; $offset += self::CHUNK_BYTES, $index++) {
                $nonce = random_bytes(self::NONCE_BYTES);
                $encrypted = openssl_encrypt(substr($bytes, $offset, self::CHUNK_BYTES), self::CIPHER, $key,
                    OPENSSL_RAW_DATA, $nonce, $tag, $this->context($version, $version->id, $index, $keyVersion), self::TAG_BYTES);
                if ($encrypted === false) {
                    throw new RuntimeException;
                }
                $insert->bindValue(1, $version->receipt_path);
                $insert->bindValue(2, $index, PDO::PARAM_INT);
                $insert->bindValue(3, $version->id, PDO::PARAM_INT);
                $insert->bindValue(4, $keyVersion);
                $insert->bindValue(5, self::FORMAT, PDO::PARAM_INT);
                $insert->bindValue(6, $nonce.$tag.$encrypted, PDO::PARAM_LOB);
                $insert->bindValue(7, $createdAt);
                if (! $insert->execute()) {
                    throw new RuntimeException;
                }
            }
        } catch (Throwable) {
            throw new RuntimeException('Private receipt storage is unavailable.');
        }
    }

    public function read(FinanceExpenseEvidenceVersion $version): ?string
    {
        $size = $version->receipt_size;
        if ($size < 1 || $size > FinanceExpenseReceipts::PROVIDER_MAX_BYTES) {
            return null;
        }

        $rows = $version->getConnection()->table(self::TABLE.' as receipt')->useWritePdo()
            ->join('finance_expense_evidence_versions as owner', 'owner.id', '=', 'receipt.evidence_version_id')
            ->where('receipt.object_id', $version->receipt_path)
            ->where('owner.receipt_path', $version->receipt_path)
            ->where('owner.finance_expense_id', $version->finance_expense_id);
        $chunkCount = intdiv($size + self::CHUNK_BYTES - 1, self::CHUNK_BYTES);
        if ($rows->count() !== $chunkCount) {
            return null;
        }

        $bytes = '';
        for ($index = 0; $index < $chunkCount; $index++) {
            $length = min(self::CHUNK_BYTES, $size - $index * self::CHUNK_BYTES);
            $chunk = (clone $rows)->where('receipt.chunk_index', $index)
                ->whereRaw('length(receipt.encrypted_chunk) = ?', [$length + self::NONCE_BYTES + self::TAG_BYTES])
                ->first(['receipt.evidence_version_id', 'receipt.encryption_format', 'receipt.key_version', 'receipt.encrypted_chunk']);
            $key = $this->key($chunk?->key_version);
            if ($chunk === null || (int) $chunk->encryption_format !== self::FORMAT || $key === null) {
                return null;
            }

            $envelope = $chunk->encrypted_chunk;
            $plaintext = openssl_decrypt(substr($envelope, self::NONCE_BYTES + self::TAG_BYTES), self::CIPHER, $key,
                OPENSSL_RAW_DATA, substr($envelope, 0, self::NONCE_BYTES), substr($envelope, self::NONCE_BYTES, self::TAG_BYTES),
                $this->context($version, (int) $chunk->evidence_version_id, $index, $chunk->key_version));
            if ($plaintext === false) {
                return null;
            }
            $bytes .= $plaintext;
        }

        return $bytes;
    }

    private function supportsNativeBinding(PDO $pdo): bool
    {
        return match ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) {
            'mysql' => ! $pdo->getAttribute(PDO::ATTR_EMULATE_PREPARES),
            'sqlite' => true,
            default => false,
        };
    }

    private function key(mixed $version): ?string
    {
        if (! is_string($version) || ! preg_match('/\A[a-z][a-z0-9_-]{0,31}\z/', $version)) {
            return null;
        }
        $keys = config('finance_expenses.receipt_keys');
        $encoded = is_array($keys) ? ($keys[$version] ?? null) : null;
        $key = is_string($encoded) ? base64_decode($encoded, true) : false;

        return $key !== false && strlen($key) === 32 && base64_encode($key) === $encoded ? $key : null;
    }

    private function context(FinanceExpenseEvidenceVersion $version, int $ownerId, int $index, string $keyVersion): string
    {
        return implode("\0", ['fleet-finance-receipt', self::FORMAT, $version->finance_expense_id, $ownerId,
            $version->receipt_path, $index, $version->receipt_size, $version->receipt_mime, $version->receipt_sha256, $keyVersion]);
    }
}
