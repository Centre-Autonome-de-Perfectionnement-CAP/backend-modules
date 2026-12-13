<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <title>Fiche d'examen des dossiers CUCA-CUO</title>
    <style>
        @page {
            size: A4 landscape;
            margin: 0.5cm;
        }

        body {
            font-family: Arial, sans-serif;
            margin: 0;
            font-size: 6pt;
        }

        h1 {
            font-size: 14pt;
            margin: 0 0 4px;
            text-align: center;
        }

        .academic-year {
            font-size: 9pt;
            font-weight: bold;
            margin: 0 0 8px;
        }

        .liste {
            border-collapse: collapse;
            table-layout: fixed;
            width: 100%;
        }

        .liste th,
        .liste td {
            border: 0.5px solid #000;
            overflow-wrap: break-word;
            padding: 3px 2px;
            vertical-align: top;
        }

        .liste th {
            font-size: 6pt;
            text-align: center;
        }

        .liste td:first-child {
            text-align: center;
        }

        thead {
            display: table-header-group;
        }

        tr {
            page-break-inside: avoid;
        }
    </style>
</head>
<body>
    <h1>FICHE D'EXAMEN DES DOSSIERS CUCA_CUO</h1>
    <p class="academic-year">ANNÉE ACADÉMIQUE {{ $academicYear }}</p>

    <table class="liste">
        <colgroup>
            <col style="width: 3%">
            <col style="width: 5%">
            <col style="width: 5%">
            <col style="width: 6%">
            <col style="width: 3%">
            <col style="width: 5%">
            <col style="width: 5%">
            <col style="width: 5%">
            <col style="width: 3%">
            <col style="width: 6%">
            <col style="width: 8%">
            <col style="width: 5%">
            <col style="width: 6%">
            <col style="width: 5%">
            <col style="width: 6%">
            <col style="width: 9%">
            <col style="width: 6%">
            <col style="width: 9%">
        </colgroup>
        <thead>
            <tr>
                @foreach($reviewColumns as $header)
                    <th>{{ $header }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @foreach($reviewRows as $row)
                <tr>
                    @foreach($reviewColumns as $key => $header)
                        <td>{{ $row[$key] ?? '' }}</td>
                    @endforeach
                </tr>
            @endforeach
        </tbody>
    </table>
</body>
</html>
