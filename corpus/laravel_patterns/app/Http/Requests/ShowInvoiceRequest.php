<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ShowInvoiceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->id === $this->route('invoice')->user_id;
    }

    public function rules(): array
    {
        return [];
    }
}
