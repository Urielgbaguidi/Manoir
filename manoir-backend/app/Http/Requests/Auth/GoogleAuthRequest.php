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
            // `code` : flux OAuth actuel. `credential` reste accepte un temps
            // pour les pages ouvertes avant le deploiement du frontend.
            'code' => ['nullable', 'required_without:credential', 'string', 'max:4096'],
            'credential' => ['nullable', 'required_without:code', 'string', 'max:4096'],
        ];
    }
}
