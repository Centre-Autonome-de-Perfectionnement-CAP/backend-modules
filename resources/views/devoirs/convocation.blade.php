<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<title>Convocation surveillance</title>
<style>
  body { font-family: DejaVu Sans, sans-serif; font-size: 12px; color: #111; }
  h1   { font-size: 14px; text-align: center; }
  .bloc { margin: 12px 0; }
  .label { font-weight: bold; display: inline-block; width: 160px; }
  .footer { margin-top: 30px; font-size: 10px; color: #666; text-align: right; }
</style>
</head>
<body>
<h1>CONVOCATION DE SURVEILLANCE — CAP-EPAC</h1>

<div class="bloc">
  <p><span class="label">Devoir :</span> {{ $devoir->intitule }}</p>
  <p><span class="label">Matière :</span> {{ $devoir->matiere_libelle ?? '—' }}</p>
  <p><span class="label">Date :</span> {{ $devoir->date?->format('d/m/Y') }}</p>
  <p><span class="label">Heure :</span> {{ $devoir->heure_debut?->format('H:i') }} ({{ $devoir->duree_minutes }} min)</p>
  <p><span class="label">Salle :</span> {{ $devoir->salle_libelle ?? '—' }}</p>
  <p><span class="label">Rôle :</span> {{ ucfirst($surv->role_surveillance) }}</p>
</div>

<div class="bloc">
  <p>Vous êtes convoqué(e) en tant que <strong>{{ $surv->role_surveillance }}</strong>
  pour la surveillance du devoir ci-dessus. Merci d'être présent(e) 15 minutes avant l'heure.</p>
</div>

<div class="footer">
  <p>Document généré le {{ now()->format('d/m/Y à H:i') }}</p>
</div>
</body>
</html>
