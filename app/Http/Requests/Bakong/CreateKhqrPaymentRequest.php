<?php

namespace App\Http\Requests\Bakong;

use Illuminate\Foundation\Http\FormRequest;

class CreateKhqrPaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'order_id' => ['nullable', 'integer', 'min:1', 'required_without:invoice_number'],
            'invoice_number' => ['nullable', 'string', 'max:100', 'required_without:order_id'],
            'refresh' => ['nullable', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'order_id.required_without' => 'Order ID or invoice number is required to generate a Bakong KHQR payment.',
            'invoice_number.required_without' => 'Invoice number or order ID is required to generate a Bakong KHQR payment.',
        ];
    }
}
