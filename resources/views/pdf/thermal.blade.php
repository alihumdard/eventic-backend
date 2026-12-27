{{--
    Thermal printed ticket (layout N4): 80 mm roll, 72 mm printable, one ticket per page so the
    printer cuts after each one. Pure black on white: thermal heads cannot print grey or colour.
    Printed through the QZ Tray print bridge at the box office (section 8.2, week 4).
--}}
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
<meta charset="utf-8">
<title>{{ __('tickets.pdf_title', ['reference' => $order->reference]) }}</title>
<style>
    @page { size: 80mm 175mm; margin: 4mm 4mm 3mm; }
    * { font-family: 'DejaVu Sans', sans-serif; color: #000; }
    body { margin: 0; font-size: 8.5pt; line-height: 1.3; }
    .page { page-break-after: always; }
    .page:last-child { page-break-after: auto; }
    .center { text-align: center; }
    .brand { font-size: 15pt; font-weight: bold; letter-spacing: .5px; }
    .kind { font-size: 7pt; letter-spacing: 2px; text-transform: uppercase; margin-top: 1px; }
    .rule { border-top: 1.2px dashed #000; margin: 6px 0; }
    .rule-solid { border-top: 1.5px solid #000; margin: 6px 0; }
    .title { font-size: 12.5pt; font-weight: bold; line-height: 1.2; margin: 2px 0 4px; }
    .meta { font-size: 8.5pt; }
    .cat { background: #000; color: #fff; font-size: 11pt; font-weight: bold; padding: 4px 6px; text-align: center; letter-spacing: .5px; }
    .cat span { color: #fff; }
    table.kv { width: 100%; border-collapse: collapse; margin-top: 5px; }
    table.kv td { padding: 1.5px 0; vertical-align: top; font-size: 8.5pt; }
    table.kv td.v { text-align: right; font-weight: bold; }
    .seat { font-size: 20pt; font-weight: bold; letter-spacing: 1px; line-height: 1.1; }
    .seat-label { font-size: 7pt; letter-spacing: 1.5px; text-transform: uppercase; }
    .qr { width: 44mm; height: 44mm; }
    .code { font-family: 'DejaVu Sans Mono', monospace; font-size: 12pt; font-weight: bold; letter-spacing: 2px; }
    .small { font-size: 7pt; line-height: 1.35; }
</style>
</head>
<body>
@foreach ($tickets as $i => $t)
<div class="page">
    <div class="center">
        <div class="brand">EvenTIC</div>
        <div class="kind">{{ __('tickets.ticket') }} · {{ __('tickets.of', ['n' => $i + 1, 'total' => $tickets->count()]) }}</div>
    </div>
    <div class="rule-solid"></div>

    <div class="title">{{ $title }}</div>
    <div class="meta">
        {{ $date }}@if ($time) · {{ $time }}@endif<br>
        {{ $event->venue_name }}@if ($event->city), {{ $event->city }}@endif
    </div>

    <div class="rule"></div>
    <div class="cat"><span>{{ $t['category'] }}</span></div>

    <table class="kv">
        <tr>
            <td style="width:50%;">
                <div class="seat-label">{{ __('tickets.seat') }}</div>
                <div class="seat">{{ $t['seat'] ?: '—' }}</div>
            </td>
            <td style="width:50%; text-align:right;">
                <div class="seat-label">{{ __('tickets.price') }}</div>
                <div class="seat" style="font-size:13pt;">{{ $t['price'] > 0 ? number_format($t['price'], 0, ',', ' ').' FCFA' : __('tickets.free') }}</div>
            </td>
        </tr>
    </table>

    <div class="center" style="margin-top:6px;">
        <img class="qr" src="{{ $t['qr'] }}" alt="">
        <div class="code">{{ $t['code'] }}</div>
    </div>

    <div class="rule"></div>
    <table class="kv">
        @if ($t['holder'])
            <tr><td>{{ __('tickets.holder') }}</td><td class="v">{{ $t['holder'] }}</td></tr>
        @endif
        <tr><td>{{ __('tickets.order') }}</td><td class="v">{{ $order->reference }}</td></tr>
        <tr><td>{{ $order->channel === 'pos' ? __('tickets.channel_pos') : __('tickets.channel_online') }}</td><td class="v">{{ $sold }}</td></tr>
        @if ($event->organizer)
            <tr><td colspan="2" class="small" style="padding-top:3px;">{{ __('tickets.organizer', ['name' => $event->organizer->name]) }}</td></tr>
        @endif
    </table>

    <div class="rule"></div>
    <div class="center small">
        {{ __('tickets.thermal_entry') }}<br>
        {{ __('tickets.thermal_refund') }}<br>
        <strong>{{ $site }}</strong>
    </div>
</div>
@endforeach
</body>
</html>
