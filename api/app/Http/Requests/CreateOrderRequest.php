<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class CreateOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['Idempotency-Key' => $this->header('Idempotency-Key')]);
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'Idempotency-Key' => ['required', 'string', 'min:8', 'max:255'],
            'customerId' => ['required', 'string', 'max:20'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.productId' => ['required', 'string', 'max:20'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:100000'],
        ];
    }
}
