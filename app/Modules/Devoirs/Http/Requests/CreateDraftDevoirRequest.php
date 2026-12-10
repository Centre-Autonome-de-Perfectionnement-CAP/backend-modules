<?php

namespace App\Modules\Devoirs\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Création d'un brouillon minimal depuis le wizard (étape 0).
 * Seul l'intitulé et le type sont requis à ce stade.
 * Les classes, dates et consignes sont complétées par les blocs suivants.
 */
class CreateDraftDevoirRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'intitule'      => ['required', 'string', 'max:200'],
            'type'          => ['required', 'in:surveille,non_surveille'],
            'nature'        => ['nullable', 'in:devoir,composition,controle_continu,travail'],
            'enseignant_id' => ['nullable', 'integer'],
        ];
    }

    public function messages(): array
    {
        return [
            'intitule.required' => 'L\'intitulé est obligatoire.',
        ];
    }
}
