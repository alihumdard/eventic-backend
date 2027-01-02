{{-- Screen 31 PDF export: sales report of an organizer for a period. dompdf: tables only. --}}
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
<meta charset="utf-8">
<title>{{ __('reports.title') }}</title>
<style>
    @page { margin: 14mm 12mm; }
    * { font-family: 'DejaVu Sans', sans-serif; }
    body { margin: 0; color: #1f1b2e; font-size: 9pt; }
    .head { background: #1e0a45; color: #fff; padding: 14px 18px; border-radius: 10px; }
    .brand { font-size: 13pt; font-weight: bold; }
    .brand span { color: #c084fc; }
    .title { font-size: 16pt; font-weight: bold; margin-top: 6px; }
    .meta { font-size: 9pt; color: #ddd6fe; margin-top: 3px; }
    .stats { width: 100%; border-collapse: separate; border-spacing: 6px; margin: 8px -6px 4px; }
    .stat { background: #f5f3ff; border-radius: 8px; padding: 8px 10px; width: 16.6%; vertical-align: top; }
    .stat b { display: block; font-size: 10pt; color: #1e0a45; white-space: nowrap; }
    .stat small { font-size: 7pt; color: #6b6780; }
    h2 { font-size: 11pt; color: #1e0a45; margin: 14px 0 6px; }
    table.list { width: 100%; border-collapse: collapse; }
    table.list th { background: #ede9fe; color: #4c1d95; font-size: 7.5pt; text-transform: uppercase; text-align: left; padding: 5px 6px; }
    table.list td { border-bottom: 1px solid #ede9fe; padding: 5px 6px; }
    .r { text-align: right; white-space: nowrap; }
    .nw { white-space: nowrap; }
    .half { width: 49%; vertical-align: top; }
    .note { font-size: 7.5pt; color: #6b6780; margin-top: 14px; }
</style>
</head>
<body>
    <div class="head">
        <div class="brand">Even<span>TIC</span></div>
        <div class="title">{{ __('reports.title') }} · {{ $organizer->name }}</div>
        <div class="meta">
            {{ __('reports.from_to', ['from' => $day($data['period']['from']), 'to' => $day($data['period']['to'])]) }}
            · {{ $eventTitle ?? __('reports.all_events') }}
        </div>
    </div>

    @php($s = $data['stats'])
    <table class="stats">
        <tr>
            @foreach (['orders', 'tickets', 'checked_in'] as $k)
                <td class="stat"><b>{{ number_format($s[$k], 0, ',', ' ') }}</b><small>{{ __("reports.stats.$k") }}</small></td>
            @endforeach
            @foreach (['revenue', 'commission', 'net'] as $k)
                <td class="stat"><b>{{ $fmt($s[$k]) }}</b><small>{{ __("reports.stats.$k") }}</small></td>
            @endforeach
        </tr>
    </table>

    <h2>{{ __('reports.sections.events') }}</h2>
    <table class="list">
        <tr>
            <th>{{ __('reports.cols.event') }}</th>
            <th>{{ __('reports.cols.date') }}</th>
            <th class="r">{{ __('reports.stats.tickets') }}</th>
            <th class="r">{{ __('reports.stats.revenue') }}</th>
            <th class="r">{{ __('reports.stats.net') }}</th>
            <th class="r">{{ __('reports.cols.attendance') }}</th>
        </tr>
        @foreach ($data['events'] as $e)
            <tr>
                <td>{{ $e['title'] }}</td>
                <td class="nw">{{ $e['starts_at'] ? $day(substr($e['starts_at'], 0, 10)) : '—' }}</td>
                <td class="r">{{ $e['tickets'] }} / {{ $e['capacity'] }}</td>
                <td class="r">{{ $fmt($e['revenue']) }}</td>
                <td class="r">{{ $fmt($e['net']) }}</td>
                <td class="r">{{ $e['attendance'] === null ? '—' : $e['attendance'].' %' }}</td>
            </tr>
        @endforeach
    </table>

    <table style="width:100%; margin-top: 4px;">
        <tr>
            <td class="half">
                <h2>{{ __('reports.sections.categories') }}</h2>
                <table class="list">
                    <tr><th>{{ __('reports.cols.category') }}</th><th class="r">{{ __('reports.stats.tickets') }}</th><th class="r">{{ __('reports.cols.amount') }}</th></tr>
                    @forelse ($data['categories'] as $c)
                        <tr><td>{{ $c['name'] ?? __('reports.others') }}</td><td class="r">{{ $c['tickets'] }}</td><td class="r">{{ $fmt($c['revenue']) }}</td></tr>
                    @empty
                        <tr><td colspan="3">{{ __('reports.none') }}</td></tr>
                    @endforelse
                </table>
            </td>
            <td style="width:2%"></td>
            <td class="half">
                <h2>{{ __('reports.sections.channels') }}</h2>
                <table class="list">
                    <tr><th>{{ __('reports.cols.channel') }}</th><th class="r">{{ __('reports.stats.tickets') }}</th><th class="r">{{ __('reports.cols.amount') }}</th></tr>
                    @foreach ($data['channels'] as $key => $c)
                        <tr><td>{{ __("reports.channels.$key") }}</td><td class="r">{{ $c['tickets'] }}</td><td class="r">{{ $fmt($c['revenue']) }}</td></tr>
                    @endforeach
                </table>
                <h2>{{ __('reports.sections.payments') }}</h2>
                <table class="list">
                    <tr><th>{{ __('reports.cols.provider') }}</th><th class="r">{{ __('reports.cols.count') }}</th><th class="r">{{ __('reports.cols.amount') }}</th></tr>
                    @forelse ($data['payments'] as $p)
                        <tr><td>{{ __('reports.providers.'.$p['provider']) }}</td><td class="r">{{ $p['count'] }}</td><td class="r">{{ $fmt($p['amount']) }}</td></tr>
                    @empty
                        <tr><td colspan="3">{{ __('reports.none') }}</td></tr>
                    @endforelse
                </table>
            </td>
        </tr>
    </table>

    <p class="note">{{ __('reports.note') }} {{ __('reports.generated', ['date' => now('Africa/Niamey')->locale(app()->getLocale())->isoFormat('D MMM YYYY HH:mm')]) }}</p>
</body>
</html>
