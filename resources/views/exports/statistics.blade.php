<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <style>
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 9px; color: #10201f; }
        h1 { font-size: 16px; margin: 0 0 4px; color: #0f766e; }
        h2 { font-size: 12px; margin: 16px 0 4px; }
        p { margin: 2px 0; }
        .muted { color: #5d6f6e; }
        table { width: 100%; border-collapse: collapse; margin-top: 4px; }
        th, td { border: 1px solid #cfd8d7; padding: 3px 5px; text-align: right; }
        th { background: #e6f1f0; }
        td:first-child, th:first-child { text-align: left; }
        .summary td:last-child { font-weight: bold; }
    </style>
</head>
<body>
    <h1>Statistiques — EDEN Planning</h1>
    <p class="muted">Période : {{ $periodText }}</p>
    <p class="muted">Périmètre : {{ $scopeText }}</p>
    <p class="muted">Généré le {{ $generated }}</p>

    <h2>Synthèse</h2>
    <table class="summary">
        @foreach ($summary as [$label, $value])
            <tr><td>{{ $label }}</td><td>{{ $value }}</td></tr>
        @endforeach
    </table>

    @if (count($userRows))
        <h2>Par collaborateur</h2>
        <table>
            <tr>@foreach ($headers as $header)<th>{{ $header }}</th>@endforeach</tr>
            @foreach ($userRows as $row)
                <tr>@foreach ($row as $cell)<td>{{ $cell }}</td>@endforeach</tr>
            @endforeach
        </table>
    @endif

    @if (count($categoryRows))
        <h2>Par catégorie</h2>
        <table>
            <tr>
                @foreach ($headers as $i => $header)
                    <th>{{ $i === 0 ? 'Catégorie' : $header }}</th>
                @endforeach
            </tr>
            @foreach ($categoryRows as $row)
                <tr>@foreach ($row as $cell)<td>{{ $cell }}</td>@endforeach</tr>
            @endforeach
        </table>
    @endif

    <p class="muted" style="margin-top:14px">
        Tâches comptées : tâches dont l'échéance tombe dans la période, hors annulées et hors tâches encore ouvertes et pas encore échues.
        Les tâches non évaluées ne sont pas comptées comme négatives.
    </p>
</body>
</html>