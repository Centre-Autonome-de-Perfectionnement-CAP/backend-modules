<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<title>PV {{ $pv->numero }}</title>
<style>
  body { font-family: DejaVu Sans, sans-serif; font-size: 11px; color: #111; }
  h1   { font-size: 15px; text-align: center; margin-bottom: 4px; }
  h2   { font-size: 12px; border-bottom: 1px solid #333; margin-top: 14px; margin-bottom: 6px; }
  .meta  { width: 100%; border-collapse: collapse; margin-bottom: 10px; }
  .meta td { padding: 3px 6px; vertical-align: top; }
  .meta .label { font-weight: bold; width: 180px; }
  table.liste { width: 100%; border-collapse: collapse; font-size: 10px; }
  table.liste th { background: #eee; border: 1px solid #bbb; padding: 3px 5px; text-align: left; }
  table.liste td { border: 1px solid #ddd; padding: 3px 5px; }
  .footer { margin-top: 20px; font-size: 10px; text-align: right; color: #555; }
  .qr-label { font-size: 9px; color: #888; }
</style>
</head>
<body>

<h1>CENTRE D'APPUI PÉDAGOGIQUE — CAP-EPAC</h1>
<h1>PROCÈS-VERBAL DE SURVEILLANCE</h1>
<p style="text-align:center; font-size:10px;">N° {{ $pv->numero }}</p>

<h2>Identification du devoir</h2>
<table class="meta">
  <tr><td class="label">Intitulé</td><td>{{ $devoir->intitule }}</td></tr>
  <tr><td class="label">Matière</td><td>{{ $devoir->matiere_libelle ?? '—' }}</td></tr>
  <tr><td class="label">Enseignant</td><td>{{ $devoir->enseignant_nom ?? '—' }}</td></tr>
  <tr><td class="label">Salle</td><td>{{ $devoir->salle_libelle ?? '—' }}</td></tr>
  <tr><td class="label">Date prévue</td><td>{{ $devoir->date?->format('d/m/Y') ?? '—' }}</td></tr>
  <tr><td class="label">Heure de début réelle</td><td>{{ $pv->debut_reel?->format('H:i') ?? '—' }}</td></tr>
  <tr><td class="label">Heure de fin réelle</td><td>{{ $pv->fin_reelle?->format('H:i') ?? '—' }}</td></tr>
</table>

<h2>Résultats de présence</h2>
<table class="meta">
  <tr><td class="label">Présents</td><td>{{ $pv->presents }}</td></tr>
  <tr><td class="label">Absents</td><td>{{ $pv->absents }}</td></tr>
  <tr><td class="label">Retards</td><td>{{ $pv->retards }}</td></tr>
  <tr><td class="label">Copies ramassées</td><td>{{ $pv->copies_ramassees }}</td></tr>
</table>

@if($devoir->incidents && $devoir->incidents->isNotEmpty())
<h2>Incidents</h2>
<table class="liste">
  <thead>
    <tr><th>Heure</th><th>Type</th><th>Description</th></tr>
  </thead>
  <tbody>
    @foreach($devoir->incidents as $inc)
    <tr>
      <td>{{ $inc->heure_incident }}</td>
      <td>{{ str_replace('_', ' ', $inc->type) }}</td>
      <td>{{ $inc->description }}</td>
    </tr>
    @endforeach
  </tbody>
</table>
@endif

@if($pv->observations)
<h2>Observations générales</h2>
<p>{{ $pv->observations }}</p>
@endif

<h2>Validation</h2>
<table class="meta">
  <tr><td class="label">Statut PV</td><td>{{ strtoupper($pv->statut) }}</td></tr>
  <tr><td class="label">Validé le</td><td>{{ $pv->valide_le?->format('d/m/Y H:i') ?? '—' }}</td></tr>
</table>

<div class="footer">
  <p>Document généré le {{ now()->format('d/m/Y à H:i') }}</p>
  <p class="qr-label">Code de vérification : {{ $pv->qr_token }}</p>
</div>

</body>
</html>
