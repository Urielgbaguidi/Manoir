<?php

namespace App\Http\Requests\Auth;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class GoogleAuthRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ! $this->filled('code') || $this->header('X-Requested-With') === 'XMLHttpRequest';
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            // `code` is used by the current OAuth flow. Keep `credential`
            // briefly for pages opened before the frontend deployment.
            'code' => ['nullable', 'required_without:credential', 'string', 'max:4096'],
            'credential' => ['nullable', 'required_without:code', 'string', 'max:4096'],
        ];
    }
}
