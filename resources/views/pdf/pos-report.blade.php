{{-- Screen N3: end-of-day till report, on 80 mm thermal paper or A4. dompdf: tables only. --}}
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
<meta charset="utf-8">
<title>{{ __('pos.report.title') }}</title>
<style>
    @page { margin: {{ $thermal ? '4mm 3mm' : '16mm 14mm' }}; }
    * { font-family: 'DejaVu Sans', sans-serif; }
    body { margin: 0; color: #111; font-size: {{ $thermal ? '7.5pt' : '10pt' }}; }
    .wrap { {{ $thermal ? '' : 'width: 120mm; margin: 0 auto;' }} }
    .brand { text-align: center; font-size: {{ $thermal ? '12pt' : '16pt' }}; font-weight: bold; }
    .title { text-align: center; font-weight: bold; margin: 2px 0 6px; text-transform: uppercase; letter-spacing: .5px; }
    table { width: 100%; border-collapse: collapse; }
    td { padding: 2px 0; vertical-align: top; }
    .r { text-align: right; white-space: nowrap; }
    .sep { border-top: 1px dashed #555; margin: 6px 0; }
    .big td { font-size: {{ $thermal ? '9pt' : '12pt' }}; font-weight: bold; }
    .h { font-weight: bold; margin: 4px 0 2px; }
    .muted { color: #555; }
    .sign { height: 28px; border-bottom: 1px solid #555; }
</style>
</head>
<body>
<div class="wrap">
    <div class="brand">EvenTIC</div>
    <div class="title">{{ __('pos.report.title') }} #{{ $r['session'] }}</div>
    <table>
        <tr><td class="muted">{{ __('pos.report.event') }}</td><td class="r">{{ $r['event'] }}</td></tr>
        @if ($r['venue'])<tr><td></td><td class="r">{{ $r['venue'] }}</td></tr>@endif
        <tr><td class="muted">{{ __('pos.report.staff') }}</td><td class="r">{{ $r['staff'] }}</td></tr>
        <tr><td class="muted">{{ __('pos.report.opened') }}</td><td class="r">{{ $dt($r['opened_at']) }}</td></tr>
        <tr><td class="muted">{{ __('pos.report.closed') }}</td><td class="r">{{ $r['closed_at'] ? $dt($r['closed_at']) : __('pos.report.still_open') }}</td></tr>
    </table>
    <div class="sep"></div>
    <table>
        <tr><td>{{ __('pos.report.orders') }}</td><td class="r">{{ $r['orders'] }}</td></tr>
        <tr><td>{{ __('pos.report.tickets') }}</td><td class="r">{{ $r['tickets'] }}</td></tr>
        <tr><td>{{ __('pos.report.cash') }}</td><td class="r">{{ $fmt($r['cash']) }}</td></tr>
        <tr><td>{{ __('pos.report.mobile') }}</td><td class="r">{{ $fmt($r['mobile']) }}</td></tr>
    </table>
    <table class="big"><tr><td>{{ __('pos.report.total') }}</td><td class="r">{{ $fmt($r['total']) }}</td></tr></table>
    <div class="sep"></div>
    <div class="h">{{ __('pos.report.by_method') }}</div>
    <table>
        @forelse ($r['providers'] as $p)
            <tr><td>{{ __('pos.providers.'.$p['provider']) }} ({{ $p['count'] }})</td><td class="r">{{ $fmt($p['amount']) }}</td></tr>
        @empty
            <tr><td class="muted">—</td><td></td></tr>
        @endforelse
    </table>
    <div class="h">{{ __('pos.report.by_category') }}</div>
    <table>
        @forelse ($r['categories'] as $c)
            <tr><td>{{ $c['name'] }} × {{ $c['tickets'] }}</td><td class="r">{{ $fmt($c['amount']) }}</td></tr>
        @empty
            <tr><td class="muted">—</td><td></td></tr>
        @endforelse
    </table>
    @if ($r['cancelled'])
        <table><tr><td class="muted">{{ __('pos.report.cancelled') }}</td><td class="r">{{ $r['cancelled'] }}</td></tr></table>
    @endif
    <div class="sep"></div>
    <table>
        <tr><td>{{ __('pos.report.float') }}</td><td class="r">{{ $fmt($r['opening_float']) }}</td></tr>
        <tr><td>{{ __('pos.report.expected') }}</td><td class="r">{{ $fmt($r['expected_cash']) }}</td></tr>
        <tr><td>{{ __('pos.report.counted') }}</td><td class="r">{{ $r['counted_cash'] === null ? '—' : $fmt($r['counted_cash']) }}</td></tr>
    </table>
    @if ($r['difference'] !== null)
        <table class="big"><tr><td>{{ __('pos.report.difference') }}</td><td class="r">{{ $r['difference'] > 0 ? '+' : '' }}{{ $fmt($r['difference']) }}</td></tr></table>
    @endif
    @if ($r['note'])
        <p><span class="muted">{{ __('pos.report.note') }} :</span> {{ $r['note'] }}</p>
    @endif
    <div class="sep"></div>
    <table>
        <tr><td style="width:48%" class="muted">{{ __('pos.report.signature') }}</td><td style="width:4%"></td><td style="width:48%" class="muted">{{ __('pos.report.signature_manager') }}</td></tr>
        <tr><td class="sign"></td><td></td><td class="sign"></td></tr>
    </table>
    <p class="muted" style="text-align:center; margin-top:8px">{{ __('pos.report.generated', ['date' => now('Africa/Niamey')->format('d/m/Y H:i')]) }}</p>
</div>
</body>
</html>
