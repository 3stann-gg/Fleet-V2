<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>{{ $title }}</title>
    <style>
        @page { margin: 18mm 14mm 16mm; }
        body { font-family: "DejaVu Sans", sans-serif; font-size: 9pt; color: #1f2937; }
        h1 { font-size: 15pt; margin: 0 0 4pt; }
        .meta { margin: 0 0 2pt; color: #4b5563; }
        .notice { margin: 8pt 0 10pt; padding: 5pt 7pt; border: 1px solid #d1d5db; background: #f9fafb; }
        table { width: 100%; border-collapse: collapse; }
        thead { display: table-header-group; }
        th { background: #e5e7eb; text-align: left; font-weight: bold; }
        th, td { border: 1px solid #d1d5db; padding: 3pt 4pt; vertical-align: top; word-wrap: break-word; }
        tr { page-break-inside: avoid; }
        .empty { padding: 8pt; text-align: center; color: #6b7280; }
    </style>
</head>
<body>
    <h1>{{ $title }}</h1>
    <p class="meta">Generated {{ $generatedAt }} by {{ $generatedBy }}</p>
    @foreach ($filterSummary as $filter)
        <p class="meta">{{ $filter['label'] }}: {{ $filter['value'] }}</p>
    @endforeach
    <p class="notice">Confidential fleet record. Opening this file requires the password set when it was exported.</p>

    <table>
        <thead>
            <tr>
                @foreach ($headers as $header)
                    <th>{{ $header }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @forelse ($rows as $row)
                <tr>
                    @foreach ($row as $cell)
                        <td>{{ is_float($cell) ? number_format($cell, 2) : (is_bool($cell) ? ($cell ? 'Yes' : 'No') : $cell) }}</td>
                    @endforeach
                </tr>
            @empty
                <tr>
                    <td class="empty" colspan="{{ max(count($headers), 1) }}">No records match these filters.</td>
                </tr>
            @endforelse
        </tbody>
    </table>
</body>
</html>
