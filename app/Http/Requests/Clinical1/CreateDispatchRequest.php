<?php

namespace App\Http\Requests\Clinical1;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\Rule;
use stdClass;

final class CreateDispatchRequest extends FormRequest
{
    private const ZONES = ['ER', 'WARD', 'MAIN_ENTRANCE', 'OUTSIDE'];

    private const PAYLOAD_FIELDS = ['request_ref', 'priority', 'pickup_zone', 'destination_zone', 'needs', 'passenger_count', 'location_refs'];

    public function validationData(): array
    {
        $body = $this->getContent();
        if (! $this->isJson()) {
            throw new HttpResponseException(response()->json(['message' => 'A JSON request body is required.'], 415));
        }

        if (strlen($body) > 4096) {
            throw new HttpResponseException(response()->json(['message' => 'Request body exceeds the size limit.'], 413));
        }

        // Reading the raw JSON preserves opaque references through Laravel's string normalization.
        $payload = json_decode($body, false, 16);
        if (! $payload instanceof stdClass || $this->query->count() !== 0
            || array_diff(array_keys((array) $payload), self::PAYLOAD_FIELDS) !== []) {
            $this->invalidPayload();
        }

        $needs = property_exists($payload, 'needs') ? $payload->needs : [];
        if (! $needs instanceof stdClass && $needs !== []) {
            $this->invalidPayload();
        }

        if (property_exists($payload, 'location_refs')) {
            if (! $payload->location_refs instanceof stdClass) {
                $this->invalidPayload();
            }
            $payload->location_refs = (array) $payload->location_refs;
        }

        $keys = $this->headers->all('Idempotency-Key');

        return [...(array) $payload, 'needs' => (array) $needs, 'idempotency_key' => count($keys) === 1 ? $keys[0] : null];
    }

    public function rules(): array
    {
        return [
            'request_ref' => ['required', 'string', 'max:191', 'regex:/\A[^\p{Cc}]+\z/u'],
            'priority' => ['required', 'string', Rule::in(['EMERGENCY', 'URGENT', 'ROUTINE'])],
            'pickup_zone' => ['required', 'string', Rule::in(self::ZONES)],
            'destination_zone' => ['required', 'string', Rule::in(self::ZONES)],
            'needs' => ['array:stretcher_required,oxygen_support,wheelchair'],
            'needs.stretcher_required' => ['sometimes', 'required', 'boolean:strict'],
            'needs.oxygen_support' => ['sometimes', 'required', 'boolean:strict'],
            'needs.wheelchair' => ['sometimes', 'required', 'boolean:strict'],
            'location_refs' => ['sometimes', 'required', 'array:origin,destination'],
            'location_refs.origin' => ['required_with:location_refs', 'string', 'regex:/\A[A-Za-z0-9][A-Za-z0-9_-]{0,63}\z/'],
            'location_refs.destination' => ['required_with:location_refs', 'string', 'different:location_refs.origin', 'regex:/\A[A-Za-z0-9][A-Za-z0-9_-]{0,63}\z/'],
            'passenger_count' => ['required', 'integer:strict', 'between:1,20'],
            'idempotency_key' => ['required', 'string', 'regex:/\A[A-Za-z0-9._:-]{1,191}\z/'],
        ];
    }

    /** @return array{request_ref: string, priority: string, pickup_zone: string, destination_zone: string, passenger_count: int, needs: array<string, bool>} */
    public function receiptPayload(): array
    {
        $payload = $this->safe()->only(self::PAYLOAD_FIELDS);
        ksort($payload['needs']);
        if (isset($payload['location_refs'])) {
            ksort($payload['location_refs']);
        }
        ksort($payload);

        return $payload;
    }

    private function invalidPayload(): never
    {
        throw new HttpResponseException(response()->json(['message' => 'Invalid Clinic 1 dispatch request payload.'], 422));
    }
}
