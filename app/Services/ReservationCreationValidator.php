<?php

namespace App\Services;

use App\Models\Clinical1\DispatchReceipt;
use App\Models\Reservation;
use Illuminate\Contracts\Validation\Validator as ValidationResult;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

final class ReservationCreationValidator
{
    public function __construct(private readonly ReservationSettings $reservationSettings) {}

    public function make(array $data, bool $emergency = false, ?array $reservationSettings = null): ValidationResult
    {
        return $this->validate($data, $emergency, $reservationSettings);
    }

    public function makeForClinical1(DispatchReceipt $receipt, array $data): ValidationResult
    {
        if (! $receipt->exists || $receipt->isDirty(['id', 'request_ref', 'external_id'])) {
            throw new InvalidArgumentException('A persisted Clinic 1 receipt with its original identity is required.');
        }

        return $this->validate([...$data, 'request_type' => 'patient_transfer'], false, null, $receipt);
    }

    private function validate(array $data, bool $emergency, ?array $reservationSettings, ?DispatchReceipt $clinical1Receipt = null): ValidationResult
    {
        $reservationSettings ??= $this->reservationSettings->current();
        ['minimum' => $minimumDate, 'maximum' => $maximumDate] =
            $this->reservationSettings->scheduleDateRange($reservationSettings, $emergency);

        return Validator::make(
            $data,
            [
                'reservation_number' => [
                    'nullable',
                    'string',
                    'max:50',
                    'unique:reservations,reservation_number',
                ],
                'patient_name' => $clinical1Receipt !== null ? ['missing'] : [
                    'nullable',
                    'string',
                    'max:255',
                    Rule::requiredIf(function () use ($data) {
                        return Reservation::requiresPatientName(
                            $data['request_type'] ?? null
                        );
                    }),
                ],
                'request_type' => [
                    'required',
                    Rule::in(Reservation::supportedRequestTypes()),
                ],
                'shipment_id' => [
                    'nullable',
                    'integer',
                ],
                'vehicle_id' => [
                    'nullable',
                    'exists:vehicles,id',
                ],
                'driver_id' => [
                    'nullable',
                    'exists:drivers,id',
                ],
                'pickup_location' => [
                    'nullable',
                    'string',
                    'max:255',
                    Rule::requiredIf(function () use ($data) {
                        return ! Reservation::isSupplyDeliveryType(
                            $data['request_type'] ?? null
                        );
                    }),
                ],
                'pickup_hospital_id' => [
                    'nullable',
                    'integer',
                    Rule::exists('hospital_facilities', 'id')
                        ->where(function ($query) {
                            $query->where('status', true);
                        }),
                ],
                'destination' => [
                    'nullable',
                    'string',
                    'max:255',
                    Rule::requiredIf(function () use ($data) {
                        return ! Reservation::isSupplyDeliveryType(
                            $data['request_type'] ?? null
                        );
                    }),
                ],
                'destination_hospital_id' => [
                    'nullable',
                    'integer',
                    Rule::exists('hospital_facilities', 'id')
                        ->where(function ($query) {
                            $query->where('status', true);
                        }),
                ],
                'schedule_date' => [
                    'required',
                    $clinical1Receipt !== null ? 'date_format:Y-m-d' : 'date',
                    'after_or_equal:'.$minimumDate,
                    'before_or_equal:'.$maximumDate,
                ],
                'schedule_time' => $clinical1Receipt !== null ? ['required', 'date_format:H:i'] : ['required'],
                'priority' => [
                    'required',
                    Rule::in(Reservation::supportedPriorities()),
                ],
                'status' => [
                    'nullable',
                    'in:Pending,Approved',
                ],
                'contact_number' => [
                    'nullable',
                    'string',
                    'max:50',
                ],
                'required_capabilities' => ['nullable', 'array'],
                'required_capabilities.*' => [
                    'integer',
                    Rule::exists('vehicle_capabilities', 'id'),
                ],
                'notes' => [
                    'nullable',
                    'string',
                ],
            ],
            [
                'schedule_date.after_or_equal' => $reservationSettings['allowSameDay']
                        ? 'Reservation date cannot be earlier than today.'
                        : 'Same-day reservations are disabled. Please select a future date.',

                'schedule_date.before_or_equal' => 'Reservation date cannot be more than '.
                    $reservationSettings['maxAdvanceDays'].
                    ' days in advance.',
            ]
        );
    }
}
