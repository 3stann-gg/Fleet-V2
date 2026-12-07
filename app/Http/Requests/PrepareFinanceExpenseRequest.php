<?php

namespace App\Http\Requests;

use App\Policies\FinanceExpensePolicy;
use App\Services\FinanceExpenseReceipts;
use App\Support\FinanceExpenseAmounts;
use App\Support\FinanceExpenseContract;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\Rule;

class PrepareFinanceExpenseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null && app(FinanceExpensePolicy::class)->prepare($this->user(), $this->route('fuelLog'));
    }

    public function rules(): array
    {
        $rules = [
            'expected_evidence_version_id' => ['present', 'nullable', 'integer', 'min:1'],
            'vendor_name' => ['required', 'string', 'max:150'],
            'vendor_tin' => ['required', 'string', 'max:18', static function (string $attribute, mixed $value, \Closure $fail): void {
                if (FinanceExpenseContract::tin($value) === null) {
                    $fail('Enter a nine-digit TIN with a three-digit or five-digit branch code.');
                }
            }],
            'vendor_branch_reference' => ['nullable', 'string', 'max:160'],
            'receipt_type' => ['required', Rule::in(['OR', 'SI'])],
            'receipt_series' => ['nullable', 'string', 'max:40', 'regex:/\A[A-Za-z0-9 .\/-]+\z/'],
            'receipt_number' => ['required', 'string', 'max:50', static function (string $attribute, mixed $value, \Closure $fail): void {
                if (is_string($value) && FinanceExpenseContract::receipt('', $value) === null) {
                    $fail('Enter a receipt number including its series.');
                }
            }],
            'receipt_date' => ['required', 'date_format:Y-m-d', static function (string $attribute, mixed $value, \Closure $fail): void {
                if (! FinanceExpenseContract::dateIsCurrent($value)) {
                    $fail('Enter a valid date that is not in the future in the hospital time zone.');
                }
            }],
            'receipt' => ['nullable', 'file', 'max:'.(FinanceExpenseReceipts::inlineEnabled() ? 5120 : 10240)],
            'capstone_policy_acknowledged' => app(FinanceExpenseReceipts::class)->capstoneEnabled()
                ? ['required', 'accepted'] : ['exclude'],
            'finance_fuel_type' => ['nullable', Rule::in(FinanceExpenseContract::FUEL_TYPES)],
            'invoice_type' => ['nullable', Rule::in(['external', 'internal_stock', 'prepaid', 'reimbursement', 'unknown'])],
            'settlement_status' => ['nullable', Rule::in(['unpaid', 'paid', 'partial', 'unknown'])],
            'settlement_reference' => ['nullable', 'string', 'max:160'],
            'purchase_reference' => ['nullable', 'string', 'max:160'],
            'receipt_date_explanation' => ['nullable', 'string', 'max:500'],
            'procurement_status' => ['nullable', Rule::in(['clear', 'linked', 'unknown'])],
            'procurement_reference' => ['nullable', 'string', 'max:160'],
            'vat_treatment' => ['nullable', Rule::in(FinanceExpenseAmounts::TREATMENTS)],
            'payment_reference' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:500'],
        ];
        foreach (FinanceExpenseAmounts::SCALES as $field => $scale) {
            $rules[$field] = ['nullable', 'string', static function (string $attribute, mixed $value, \Closure $fail) use ($scale): void {
                if (FinanceExpenseAmounts::normalize($value, $scale) === null) {
                    $fail('Enter a decimal with at most '.$scale.' places.');
                }
            }];
        }

        return $rules;
    }

    protected function failedValidation(Validator $validator): never
    {
        throw new HttpResponseException(response()->json([
            'message' => 'Check the expense evidence fields.',
            'errors' => $validator->errors(),
        ], 422)->header('Cache-Control', 'private, no-store'));
    }
}
