<?php

namespace App\Services;

use DateTimeImmutable;
use SensitiveParameter;
use Throwable;

final class ClamAvFinanceExpenseScanner implements FinanceExpenseReceiptScanner
{
    public static function configured(): bool
    {
        $socket = config('finance_expenses.clamav_socket');
        $timeout = filter_var(config('finance_expenses.scan_timeout'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 15]]);

        return is_string($socket) && preg_match('~\A/(?:[A-Za-z0-9_.-]+/)*[A-Za-z0-9_.-]+\.sock\z~', $socket) === 1
            && ! str_contains($socket, '..') && $timeout !== false;
    }

    public function ready(): bool
    {
        try {
            $version = $this->command('VERSION');
            if (! is_string($version) || ! preg_match('~\AClamAV [0-9][^/\x00]*/[0-9]+/([^\x00\r\n]+)\z~', $version, $match)) {
                return false;
            }
            $updated = new DateTimeImmutable($match[1], new \DateTimeZone('UTC'));

            return $updated->getTimestamp() >= time() - 72 * 3600 && $updated->getTimestamp() <= time() + 300;
        } catch (Throwable) {
            return false;
        }
    }

    public function isClean(#[SensitiveParameter] string $bytes, string $mime): bool
    {
        return $this->ready() && $this->command('INSTREAM', $bytes) === 'stream: OK';
    }

    private function command(string $command, #[SensitiveParameter] ?string $bytes = null): ?string
    {
        if (! self::configured()) {
            return null;
        }
        $timeout = (int) config('finance_expenses.scan_timeout');
        $deadline = hrtime(true) + $timeout * 1_000_000_000;
        $stream = @stream_socket_client('unix://'.config('finance_expenses.clamav_socket'), timeout: $timeout);
        if (! is_resource($stream)) {
            return null;
        }

        try {
            if (! $this->write($stream, 'z'.$command."\0", $deadline)) {
                return null;
            }
            if ($bytes !== null) {
                foreach (str_split($bytes, 65_536) as $chunk) {
                    if (! $this->write($stream, pack('N', strlen($chunk)).$chunk, $deadline)) {
                        return null;
                    }
                }
                if (! $this->write($stream, pack('N', 0), $deadline)) {
                    return null;
                }
            }

            $response = '';
            while (strlen($response) < 1024 && $this->setDeadline($stream, $deadline)) {
                $chunk = @fread($stream, 1024 - strlen($response));
                if ($chunk === false || $chunk === '') {
                    return null;
                }
                $response .= $chunk;
                if (str_contains($response, "\0")) {
                    return str_ends_with($response, "\0") && substr_count($response, "\0") === 1 ? substr($response, 0, -1) : null;
                }
            }

            return null;
        } finally {
            fclose($stream);
        }
    }

    private function write($stream, #[SensitiveParameter] string $bytes, int $deadline): bool
    {
        while ($bytes !== '' && $this->setDeadline($stream, $deadline)) {
            $count = @fwrite($stream, $bytes);
            if (! $count) {
                return false;
            }
            $bytes = substr($bytes, $count);
        }

        return $bytes === '';
    }

    private function setDeadline($stream, int $deadline): bool
    {
        $remaining = $deadline - hrtime(true);

        return $remaining > 0 && stream_set_timeout($stream, intdiv($remaining, 1_000_000_000), max(1, intdiv($remaining % 1_000_000_000, 1000)));
    }
}
