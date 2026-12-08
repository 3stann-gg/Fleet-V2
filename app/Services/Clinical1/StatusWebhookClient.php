<?php

namespace App\Services\Clinical1;

use App\Exceptions\Clinical1\StatusWebhookFailure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Throwable;

final class StatusWebhookClient
{
    private const PATH = '/api/v1/integrations/vrds/webhooks/dispatch-status';

    private const BOARDING_PATH = '/api/v1/integrations/vrds/webhooks/transport-events';

    public function deliver(StatusEvent $event): void
    {
        $this->deliverPayload($event->body(), $event->status);
    }

    public function deliverPayload(string $body, string $status): void
    {
        if (($this->send($body, self::PATH)['status'] ?? null) !== $status) {
            throw new StatusWebhookFailure('Clinical 1 webhook returned an invalid acknowledgement.');
        }
    }

    public function deliverBoarding(string $body, string $eventId): void
    {
        if (config('clinical1.lifecycle_delivery_approved') !== true || config('clinical1.boarding_delivery_approved') !== true) {
            throw new StatusWebhookFailure('Clinical 1 boarding delivery is disabled.');
        }

        $response = $this->send($body, self::BOARDING_PATH);
        if (($response['event_type'] ?? null) !== 'PATIENT_BOARDED' || ($response['event_id'] ?? null) !== $eventId) {
            throw new StatusWebhookFailure('Clinical 1 webhook returned an invalid acknowledgement.');
        }
    }

    /** @return array<string, mixed> */
    private function send(string $body, string $path): array
    {
        if (config('clinical1.enabled') !== true || config('clinical1.status_webhook_enabled') !== true) {
            throw new StatusWebhookFailure('Clinical 1 status delivery is disabled.');
        }

        $origin = $this->origin();
        $apiKey = config('clinical1.webhook_api_key');
        $secret = config('clinical1.webhook_signing_secret');
        if (! is_string($apiKey) || trim($apiKey) === '' || preg_match('/[\r\n]/', $apiKey) === 1
            || ! is_string($secret) || trim($secret) === '') {
            throw new StatusWebhookFailure('Clinical 1 webhook credentials are not configured.');
        }

        $timestamp = (string) now()->timestamp;
        try {
            $response = Http::acceptJson()
                ->withoutRedirecting()
                ->connectTimeout(5)
                ->timeout(15)
                ->withHeaders([
                    'X-Partner-Code' => 'vrds',
                    'X-Integration-Key' => $apiKey,
                    'X-Webhook-Timestamp' => $timestamp,
                    'X-Webhook-Signature' => hash_hmac('sha256', $timestamp.'.'.$body, $secret),
                ])
                ->withBody($body, 'application/json')
                ->post($origin.$path);
        } catch (ConnectionException) {
            throw new StatusWebhookFailure('Clinical 1 webhook connection failed.', retryable: true);
        } catch (Throwable) {
            throw new StatusWebhookFailure('Clinical 1 webhook transport failed.');
        }

        $code = $response->status();
        if ($code !== 200) {
            throw new StatusWebhookFailure('Clinical 1 webhook returned HTTP '.$code.'.',
                retryable: in_array($code, [408, 429], true) || $response->serverError());
        }

        $payload = strlen($response->body()) <= 8192 ? json_decode($response->body(), true, 8) : null;
        $acknowledgement = $payload['request_id'] ?? null;
        if (($payload['success'] ?? null) !== true || ! is_array($payload['data'] ?? null)
            || ! is_string($acknowledgement) || trim($acknowledgement) === '' || strlen($acknowledgement) > 191) {
            throw new StatusWebhookFailure('Clinical 1 webhook returned an invalid acknowledgement.');
        }

        return $payload['data'];
    }

    private function origin(): string
    {
        $origin = config('clinical1.api_base_url');
        if (! is_string($origin)
            || ! preg_match('~\Ahttps://[a-z0-9.-]+(?::[1-9][0-9]{0,4})?/?\z~i', $origin)
            || filter_var($origin, FILTER_VALIDATE_URL) === false
            || (parse_url($origin, PHP_URL_PORT) ?? 443) > 65535) {
            throw new StatusWebhookFailure('Clinical 1 webhook requires a configured HTTPS origin.');
        }

        $origin = rtrim($origin, '/');
        if (app()->isProduction() && strcasecmp($origin, 'https://patientaccess.djnrmhs.com') !== 0) {
            throw new StatusWebhookFailure('The Clinic 1 webhook requires the approved production origin.');
        }

        return $origin;
    }
}
