<?php

namespace App\Modules\Devoirs\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateDevoirRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'intitule'            => ['sometimes', 'string', 'max:200'],
            'type'                => ['sometimes', 'in:surveille,non_surveille'],
            'nature'              => ['sometimes', 'in:devoir,composition,controle_continu,travail'],
            'ponderation'         => ['sometimes', 'integer', 'min:1', 'max:100'],
            'annee_academique_id' => ['sometimes', 'nullable', 'integer'],
            'semestre'            => ['sometimes', 'nullable', 'integer', 'in:1,2'],
            'matiere_id'          => ['sometimes', 'nullable', 'integer'],
            'enseignant_id'       => ['sometimes', 'nullable', 'integer'],
            'division_id'         => ['sometimes', 'nullable', 'integer'],
            'date'                => ['sometimes', 'nullable', 'date'],
            'heure_debut'         => ['sometimes', 'nullable', 'date_format:H:i'],
            'duree_minutes'       => ['sometimes', 'nullable', 'integer', 'min:15', 'max:480'],
            'date_ouverture'      => ['sometimes', 'nullable', 'date'],
            'date_limite'         => ['sometimes', 'nullable', 'date'],
            'classes'             => ['sometimes', 'array', 'min:1'],
            'classes.*'           => ['integer'],
        ];
    }
}
