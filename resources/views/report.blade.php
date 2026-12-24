<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <style>
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 10px; color: #10201f; }
        h1 { font-size: 20px; margin: 0 0 4px; color: #0f766e; }
        h2 { font-size: 13px; margin: 18px 0 4px; color: #0f766e; border-bottom: 1px solid #cfd8d7; padding-bottom: 2px; }
        p { margin: 4px 0; line-height: 1.45; }
        ul { margin: 4px 0 4px 16px; padding: 0; }
        li { margin: 2px 0; line-height: 1.4; }
        .muted { color: #5d6f6e; }
        table { width: 100%; border-collapse: collapse; margin: 6px 0; }
        th, td { border: 1px solid #cfd8d7; padding: 3px 5px; text-align: right; font-size: 9px; }
        th { background: #e6f1f0; }
        .l { text-align: left; }
    </style>
</head>
<body>
    <h1>{{ $report->title }}</h1>
    <p class="muted">Période : du {{ $from }} au {{ $to }}</p>
    <p class="muted">Périmètre : {{ $scope }}</p>
    <p class="muted">{{ $generated }}</p>

    @foreach ($sections as $section)
        <h2>{{ $section['title'] }}</h2>

        @if (! empty($section['table']))
            @php $textCols = (int) ($section['table']['text_cols'] ?? 1); @endphp
            <table>
                <tr>
                    @foreach ($section['table']['columns'] as $i => $label)
                        <th class="{{ $i < $textCols ? 'l' : '' }}">{{ $label }}</th>
                    @endforeach
                </tr>
                @foreach ($section['table']['rows'] as $row)
                    <tr>
                        @foreach ($row as $i => $cell)
                            <td class="{{ $i < $textCols ? 'l' : '' }}">{{ $cell }}</td>
                        @endforeach
                    </tr>
                @endforeach
            </table>
        @endif

        @foreach (\App\Support\ReportFormatter::blocks($section['text'] ?? '') as $block)
            @if ($block['type'] === 'ul')
                <ul>
                    @foreach ($block['items'] as $item)
                        <li>{{ $item }}</li>
                    @endforeach
                </ul>
            @else
                <p>{{ $block['text'] }}</p>
            @endif
        @endforeach
    @endforeach
</body>
</html>