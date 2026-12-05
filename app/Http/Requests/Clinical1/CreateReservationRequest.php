<?php

namespace App\Http\Requests\Clinical1;

use App\Models\Reservation;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class CreateReservationRequest extends FormRequest
{
    public function authorize(): bool
    {
        abort_unless(config('clinical1.enabled') === true && config('clinical1.preview_enabled') === true
            && config('clinical1.reservation_creation_enabled') === true, 404);

        return $this->user()->status === 'active' && $this->user()->can('create', Reservation::class);
    }

    protected function failedValidation(Validator $validator): void
    {
        request()->replace($this->only(['schedule_date', 'schedule_time', 'priority']));

        parent::failedValidation($validator);
    }

    public function rules(): array
    {
        return [
            'schedule_date' => ['required', 'date_format:Y-m-d'],
            'schedule_time' => ['required', 'date_format:H:i'],
            'priority' => ['required', Rule::in(['urgent', 'routine', 'scheduled'])],
            'patient_name' => ['missing'],
        ];
    }
}
