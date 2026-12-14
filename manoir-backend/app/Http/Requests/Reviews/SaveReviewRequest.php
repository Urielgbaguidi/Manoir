<?php

namespace App\Http\Requests\Reviews;

use App\Models\Review;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Avis d'un client : note de 1 a 5 etoiles et commentaire.
 */
class SaveReviewRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('comment'))) {
            // Espaces superflus retires ; le texte est affiche echappe.
            $this->merge(['comment' => trim(preg_replace('/[ \t]+/', ' ', $this->input('comment')))]);
        }
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'rating' => ['required', 'integer', 'between:'.Review::MIN_RATING.','.Review::MAX_RATING],
            'comment' => ['required', 'string', 'min:10', 'max:1000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'rating.required' => 'Choisissez une note de 1 à 5 étoiles.',
            'rating.between' => 'La note doit être comprise entre 1 et 5 étoiles.',
            'comment.required' => 'Écrivez quelques mots sur votre séjour.',
            'comment.min' => 'Votre commentaire doit contenir au moins 10 caractères.',
            'comment.max' => 'Votre commentaire ne peut pas dépasser 1000 caractères.',
        ];
    }
}
