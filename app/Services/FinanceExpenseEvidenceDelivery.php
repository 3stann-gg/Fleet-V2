<?php

namespace App\Services;

use App\Models\FinanceExpenseOperation;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\IpUtils;
use Throwable;

final class FinanceExpenseEvidenceDelivery
{
    public const ORIGIN = 'https://fleet.djnrmhs.com';

    public const HEADERS = [
        'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff', 'Referrer-Policy' => 'no-referrer',
        'X-Robots-Tag' => 'noindex, nofollow, noarchive',
    ];

    public function __construct(private readonly FinanceExpenseReceipts $receipts) {}

    public function enabled(): bool
    {
        return ! FinanceExpenseReceipts::inlineEnabled() && config('finance_expenses.evidence_delivery_enabled') === true
            && config('finance_expenses.evidence_base_url') === self::ORIGIN
            && (string) config('finance_expenses.evidence_ttl') === '30'
            && (string) config('app.key') !== ''
            && (! app()->isProduction() || $this->proxyCidrs() !== [])
            && $this->receipts->storageReady() && $this->receipts->scannerReady();
    }

    public function signedUrl(FinanceExpenseOperation $operation): ?string
    {
        if (! $this->enabled() || $operation->state !== 'dispatching' || $operation->evidence === null
            || $this->receipts->verifiedBytes($operation->evidence, provider: true) === null) {
            return null;
        }

        $relative = URL::temporarySignedRoute('integrations.finance.evidence', now()->addMinutes(30), ['opaqueId' => $operation->id], absolute: false);

        return self::ORIGIN.$relative;
    }

    private function proxyCidrs(): array
    {
        $cidrs = config('finance_expenses.trusted_evidence_proxies');

        return is_array($cidrs) ? array_values(array_filter($cidrs, static function (mixed $entry): bool {
            if (! is_string($entry)) {
                return false;
            }
            [$ip, $mask] = array_pad(explode('/', $entry, 2), 2, null);
            if (! filter_var($ip, FILTER_VALIDATE_IP)) {
                return false;
            }

            return $mask === null || (ctype_digit($mask) && (int) $mask >= 8 && (int) $mask <= (str_contains($ip, ':') ? 128 : 32));
        })) : [];
    }

    private function approvedRequestOrigin(Request $request): bool
    {
        if ($request->getSchemeAndHttpHost() !== self::ORIGIN || $request->headers->has('Forwarded')) {
            return false;
        }
        if (! app()->isProduction() || $request->server('HTTPS') === 'on') {
            return in_array($request->headers->get('Host'), ['fleet.djnrmhs.com', 'fleet.djnrmhs.com:443'], true);
        }
        $peer = $request->server('REMOTE_ADDR');

        return is_string($peer) && IpUtils::checkIp($peer, $this->proxyCidrs())
            && $request->headers->get('X-Forwarded-Proto') === 'https'
            && in_array($request->headers->get('Host'), ['fleet.djnrmhs.com', 'fleet.djnrmhs.com:443'], true)
            && (! $request->headers->has('X-Forwarded-Host') || $request->headers->get('X-Forwarded-Host') === $request->headers->get('Host'));
    }

    public function download(Request $request, string $opaqueId): Response
    {
        try {
            $expiry = $request->query('expires');
            $signature = $request->query('signature');
            if (! $this->approvedRequestOrigin($request) || count($request->query()) !== 2
                || ! is_string($expiry) || ! preg_match('/\A[0-9]{10}\z/', $expiry)
                || (int) $expiry <= now()->timestamp || (int) $expiry > now()->addMinutes(30)->timestamp
                || ! is_string($signature) || ! preg_match('/\A[a-f0-9]{64}\z/', $signature)
                || ! $request->hasValidRelativeSignature() || ! $this->enabled()) {
                return response('', 404, self::HEADERS);
            }
            $operation = FinanceExpenseOperation::query()->with('evidence')->find($opaqueId);
            $evidence = $operation?->evidence;
            if (! $evidence || ($operation->payload['evidence']['sha256'] ?? null) !== $evidence->receipt_sha256
                || ($bytes = $this->receipts->verifiedBytes($evidence, provider: true)) === null) {
                return response('', 404, self::HEADERS);
            }

            return response($bytes, 200, self::HEADERS + [
                'Content-Type' => $evidence->receipt_mime, 'Content-Length' => (string) $evidence->receipt_size,
                'Content-Disposition' => 'attachment; filename="receipt.'.pathinfo($evidence->receipt_path, PATHINFO_EXTENSION).'"',
            ]);
        } catch (Throwable) {
            return response('', 404, self::HEADERS);
        }
    }
}
