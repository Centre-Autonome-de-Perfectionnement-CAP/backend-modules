<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Autorisation de complément de dossier</title>
    <style>
        body {
            font-family: 'Arial', sans-serif;
            background-color: #f4f4f4;
            margin: 0;
            padding: 0;
            color: #333;
        }
        .container {
            max-width: 600px;
            margin: 20px auto;
            background-color: #ffffff;
            border-radius: 8px;
            box-shadow: 0 2px 4px rgba(0, 0, 0, 0.1);
            overflow: hidden;
        }
        .header {
            background-color: #003087;
            color: #ffffff;
            padding: 20px;
            text-align: center;
        }
        .header h1 {
            margin: 0;
            font-size: 24px;
        }
        .content {
            padding: 30px;
            line-height: 1.6;
        }
        .content p {
            margin: 0 0 15px;
        }
        .highlight {
            background-color: #e6f3ff;
            padding: 15px;
            border-radius: 5px;
            text-align: center;
            font-weight: bold;
            color: #003087;
            margin-bottom: 20px;
        }
        .notice {
            background-color: #fff8e1;
            border-left: 4px solid #f59e0b;
            padding: 12px 16px;
            border-radius: 4px;
            font-size: 14px;
            margin-bottom: 20px;
        }
        .button {
            display: inline-block;
            padding: 12px 28px;
            background-color: #003087;
            color: #ffffff;
            text-decoration: none;
            border-radius: 5px;
            font-weight: bold;
            font-size: 15px;
            margin-top: 10px;
        }
        .footer {
            background-color: #f9f9f9;
            padding: 15px;
            text-align: center;
            font-size: 14px;
            color: #666;
        }
        .footer p {
            margin: 0;
        }
        @media screen and (max-width: 600px) {
            .container { margin: 10px; }
            .header h1 { font-size: 20px; }
            .content { padding: 20px; }
        }
    </style>
</head>
<body>
    <div class="container">
        <div class="header">
            <h1>Autorisation de Complément de Dossier</h1>
        </div>
        <div class="content">
            <p>Cher(e) <strong>{{ $first_names }}</strong>,</p>
            <p>
                L'administration CAP-ÉPAC vous autorise à déposer un complément à votre dossier de candidature.
                Vous pouvez accéder directement à la page de dépôt en cliquant sur le bouton ci-dessous.
            </p>

            <div class="highlight">
                Code de suivi : <strong>{{ $tracking_code }}</strong>
            </div>

            <div class="notice">
                ⚠️ Cette autorisation est à <strong>usage unique</strong> : elle sera automatiquement consommée
                dès que vous soumettrez votre complément avec succès.
            </div>

            <p style="text-align: center;">
                <a href="{{ $complement_url }}" class="button">Accéder au formulaire de complément</a>
            </p>

            <p style="font-size: 13px; color: #666; margin-top: 20px;">
                Si le bouton ne fonctionne pas, copiez et collez ce lien dans votre navigateur :<br>
                <a href="{{ $complement_url }}" style="color: #003087; word-break: break-all;">{{ $complement_url }}</a>
            </p>

            <p>Pour toute question, contactez le bureau des admissions.</p>
        </div>
        <div class="footer">
            <p>Cordialement,<br>Bureau des Admissions – CAP-ÉPAC</p>
        </div>
    </div>
</body>
</html>
