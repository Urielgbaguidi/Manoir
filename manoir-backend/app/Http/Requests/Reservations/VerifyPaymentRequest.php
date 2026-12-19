<?php

namespace App\Http\Requests\Reservations;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Verification d'un paiement apres la fenetre FeexPay.
 *
 * La reference annoncee par le SDK n'est qu'un indice : en LIVE, le serveur
 * ne la retient que si FeexPay confirme la transaction.
 */
class VerifyPaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('transaction_id'))) {
            $this->merge(['transaction_id' => trim($this->input('transaction_id')) ?: null]);
        }
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'transaction_id' => ['nullable', 'string', 'max:100', 'regex:/^[A-Za-z0-9_\-]+$/'],
            // « failed » : le client a annule ou quitte la page de paiement. Un
            // « success » n'est retenu qu'avec le SDK FeexPay en SANDBOX.
            'outcome' => ['nullable', Rule::in(['success', 'failed'])],
            // Reseau renvoye par la fenetre FeexPay (MTN, MOOV, CARD...) : simple
            // information, la route de statut ne le donne pas.
            'network' => ['nullable', 'string', 'max:40'],
        ];
    }
}
