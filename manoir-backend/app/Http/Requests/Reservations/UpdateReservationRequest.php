<?php

namespace App\Http\Requests\Reservations;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Modification d'une demande encore en attente : dates, nombre de
 * voyageurs et demandes speciales. L'appartement reste celui demande.
 */
class UpdateReservationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('special_requests'))) {
            $this->merge(['special_requests' => trim($this->input('special_requests')) ?: null]);
        }
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'check_in' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
            'check_out' => ['required', 'date_format:Y-m-d', 'after:check_in'],
            'guests' => ['required', 'integer', 'min:1', 'max:'.config('booking.max_guests', 10)],
            'special_requests' => ['nullable', 'string', 'max:1000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'guests.required' => 'Indiquez le nombre de voyageurs.',
            'guests.integer' => 'Le nombre de voyageurs doit être un nombre entier.',
            'guests.min' => 'Il faut au moins 1 voyageur.',
            'guests.max' => 'Le nombre de voyageurs ne peut pas dépasser :max.',
            'check_in.after_or_equal' => 'La date d\'arrivée ne peut pas être dans le passé.',
            'check_out.after' => 'La date de départ doit être après la date d\'arrivée.',
        ];
    }
}
