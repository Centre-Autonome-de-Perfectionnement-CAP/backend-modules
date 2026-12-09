<?php

namespace App\Modules\Devoirs\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class CreateDevoirRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // auth:sanctum déjà appliqué ; périmètre vérifié dans le service
    }

    public function rules(): array
    {
        return [
            'intitule'            => ['required', 'string', 'max:200'],
            'type'                => ['required', 'in:surveille,non_surveille'],
            'nature'              => ['nullable', 'in:devoir,composition,controle_continu,travail'],
            'ponderation'         => ['nullable', 'integer', 'min:1', 'max:100'],
            'annee_academique_id' => ['nullable', 'integer'],
            'semestre'            => ['nullable', 'integer', 'in:1,2'],
            'matiere_id'          => ['nullable', 'integer'],
            'enseignant_id'       => ['nullable', 'integer'],
            'division_id'         => ['nullable', 'integer'],
            'date'                => ['nullable', 'date', 'required_if:type,surveille'],
            'heure_debut'         => ['nullable', 'date_format:H:i', 'required_if:type,surveille'],
            'duree_minutes'       => ['nullable', 'integer', 'min:15', 'max:480', 'required_if:type,surveille'],
            'date_ouverture'      => ['nullable', 'date', 'required_if:type,non_surveille'],
            'date_limite'         => ['nullable', 'date', 'after_or_equal:date_ouverture', 'required_if:type,non_surveille'],
            'classes'             => ['required', 'array', 'min:1'],
            'classes.*'           => ['integer'],
        ];
    }

    public function messages(): array
    {
        return [
            'intitule.required'   => 'L\'intitulé est obligatoire.',
            'date.required_if'    => 'La date est obligatoire pour un devoir surveillé.',
            'date_ouverture.required_if' => 'La date d\'ouverture est obligatoire pour un devoir non surveillé.',
            'date_limite.required_if'     => 'La date limite de dépôt est obligatoire pour un devoir non surveillé.',
            'classes.required'    => 'Au moins une classe doit être concernée.',
        ];
    }
}
