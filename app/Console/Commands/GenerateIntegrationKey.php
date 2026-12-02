<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

final class GenerateIntegrationKey extends Command
{
    protected $signature = 'fleet:integration-key {module : log1 or log2} {key-id} {--days=30 : Lifetime from 1 to 365 days}';

    protected $description = 'Generate one integration credential and its separate Fleet digest entry';

    public function handle(): int
    {
        $module = $this->argument('module');
        $id = $this->argument('key-id');
        $days = filter_var($this->option('days'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 365]]);
        if (! in_array($module, ['log1', 'log2'], true) || ! preg_match('/\A[A-Za-z][A-Za-z0-9_-]{0,63}\z/', $id) || $days === false) {
            $this->error('Use log1 or log2, a key ID beginning with a letter, and 1–365 days.');

            return self::INVALID;
        }
        $secret = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $this->line('Provider credential (share privately): '.$id.'.'.$secret);
        $this->line(($module === 'log1' ? 'LOG1_INBOUND_KEYS' : 'LOG2_SUPPLIER_PICKUP_INBOUND_KEYS').' entry:');
        $this->line(json_encode([$id => [
            'digest' => hash('sha256', $secret), 'scopes' => [$module === 'log1' ? 'transport:read' : 'supplier-pickups:read'],
            'expires_at' => now()->addDays($days)->timestamp, 'revoked' => false,
        ]], JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
