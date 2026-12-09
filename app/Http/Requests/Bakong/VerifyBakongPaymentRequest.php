<?php

namespace App\Http\Requests\Bakong;

use Illuminate\Foundation\Http\FormRequest;

class VerifyBakongPaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'payment_id' => ['nullable', 'integer', 'min:1', 'required_without:md5'],
            'md5' => ['nullable', 'string', 'size:32', 'regex:/^[a-f0-9]{32}$/i', 'required_without:payment_id'],
            'transaction_hash' => ['nullable', 'string', 'max:128'],
            'invoice_number' => ['nullable', 'string', 'max:100'],
        ];
    }
}
