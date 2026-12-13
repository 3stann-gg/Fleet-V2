<?php

namespace App\Http\Requests;

use App\Models\TrafficViolation;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ReviewTrafficViolationRequest extends FormRequest
{
    private const REVIEW_FIELDS = ['responsibility', 'responsibility_notes', 'status', 'contest_filed_date'];

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        $trafficViolation = $this->route('trafficViolation');

        return $trafficViolation instanceof TrafficViolation
            && $this->user()?->can('review', $trafficViolation) === true
            && array_diff(array_keys($this->all()), [...self::REVIEW_FIELDS, '_method', '_token']) === [];
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'responsibility' => ['required', Rule::in(array_keys(TrafficViolation::RESPONSIBILITY_LABELS))],
            'responsibility_notes' => ['required', 'string', 'max:5000'],
            'status' => ['required', Rule::in(array_keys(TrafficViolation::STATUS_LABELS))],
            'contest_filed_date' => ['nullable', 'date', 'before_or_equal:today'],
        ];
    }
}
