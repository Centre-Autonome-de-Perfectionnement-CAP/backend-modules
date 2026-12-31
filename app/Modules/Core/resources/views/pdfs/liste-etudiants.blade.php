@extends('core::pdfs.epac-base')

@section('title', 'Liste des Étudiants')

@section('body-font-size', '9px')

@section('document-title')
    LISTE DES ÉTUDIANTS
@endsection

@section('info-table')
<table class="info-table">
    <tr>
        <td><strong>Filière :</strong> {{ $filiere }}</td>
        <td><strong>Année :</strong> {{ $annee }}</td>
    </tr>
    <tr>
        <td><strong>Classe :</strong> {{ $classe }}</td>
        <td><strong>Cohorte :</strong> {{ ($cohort ?? 'all') === 'all' ? 'Toutes' : $cohort }}</td>
    </tr>
</table>
@endsection

@section('content')
<table>
    <thead>
        <tr>
            <th style="text-align:center;width:20px">N°</th>
            <th style="text-align:center;width:60px">Matricule</th>
            <th style="text-align:left;width:150px">Noms et Prénoms</th>
            <th style="text-align:center;width:25px">Sexe</th>
            <th style="text-align:center;width:20px">Red.</th>
            <th style="text-align:center;width:70px">Date naiss.</th>
            <th style="text-align:left;width:90px">Lieu naiss.</th>
            <th style="text-align:left;width:110px">Email</th>
            <th style="text-align:center;width:65px">Téléphone</th>
        </tr>
    </thead>
    <tbody>
        @forelse ($etudiants as $etudiant)
            <tr>
                <td style="text-align:center">{{ $loop->iteration }}</td>
                <td style="text-align:center">{{ $etudiant->matricule ?? 'N/A' }}</td>
                <td>{{ $etudiant->nomPrenoms ?? '' }}</td>
                <td style="text-align:center">{{ $etudiant->sexe ?? '' }}</td>
                <td style="text-align:center">{{ ($etudiant->redoublant ?? 'Non') === 'Oui' ? 'R' : '' }}</td>
                <td style="text-align:center;font-size:8px">{{ $etudiant->dateNaissance ? \Carbon\Carbon::parse($etudiant->dateNaissance)->format('d/m/Y') : '' }}</td>
                <td style="font-size:8px">{{ $etudiant->lieuNaissance ?? '' }}</td>
                <td style="font-size:8px;word-break:break-all">{{ $etudiant->email ?? '' }}</td>
                <td style="text-align:center;font-size:8px">{{ $etudiant->telephone ?? '' }}</td>
            </tr>
        @empty
            <tr>
                <td colspan="9" style="text-align:center">Aucun étudiant trouvé</td>
            </tr>
        @endforelse
    </tbody>
</table>
@endsection

@section('additional-content')
<table class="no-border">
    <tr>
        <td><strong>Effectif total : {{ count($etudiants) }} étudiant(s)</strong></td>
        <td style="text-align:right;font-size:8px">Imprimé le {{ now()->format('d/m/Y à H:i') }}</td>
    </tr>
</table>
@endsection
