{{-- PDF e-ticket (layout N4): three tickets per A4 page, each with its QR code. dompdf: tables, no flexbox. --}}
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
<meta charset="utf-8">
<title>{{ __('tickets.pdf_title', ['reference' => $order->reference]) }}</title>
<style>
    @page { margin: 14mm 12mm; }
    * { font-family: 'DejaVu Sans', sans-serif; }
    body { margin: 0; color: #1f1b2e; font-size: 10pt; }
    .ticket { width: 100%; border: 1px solid #ddd6fe; border-radius: 10px; border-collapse: separate; margin-bottom: 9mm; page-break-inside: avoid; }
    .band { background: #1e0a45; color: #fff; width: 62%; padding: 14px 18px; border-radius: 10px 0 0 10px; vertical-align: top; }
    .stub { width: 38%; padding: 12px; text-align: center; vertical-align: middle; border-left: 2px dashed #c4b5fd; }
    .brand { font-size: 13pt; font-weight: bold; letter-spacing: .3px; }
    .brand span { color: #c084fc; }
    .kind { float: right; font-size: 7.5pt; color: #c4b5fd; text-transform: uppercase; letter-spacing: 1px; margin-top: 4px; }
    .title { font-size: 15pt; font-weight: bold; margin: 10px 0 6px; line-height: 1.2; }
    .meta { font-size: 9pt; color: #ddd6fe; line-height: 1.55; }
    .grid { width: 100%; margin-top: 10px; border-collapse: collapse; }
    .grid td { padding: 4px 10px 0 0; vertical-align: top; }
    .label { font-size: 7pt; color: #a78bfa; text-transform: uppercase; letter-spacing: .6px; }
    .value { font-size: 10pt; font-weight: bold; color: #fff; }
    .cat { display: inline-block; background: #7c3aed; color: #fff; font-weight: bold; font-size: 9pt; padding: 3px 9px; border-radius: 6px; }
    .qr { width: 150px; height: 150px; }
    .code { font-family: 'DejaVu Sans Mono', monospace; font-size: 11pt; font-weight: bold; letter-spacing: 1.5px; margin-top: 4px; }
    .small { font-size: 7.5pt; color: #6b6780; margin-top: 3px; }
    .notes { font-size: 8pt; color: #6b6780; line-height: 1.5; border-top: 1px solid #ede9fe; padding-top: 8px; }
</style>
</head>
<body>
@foreach ($tickets as $i => $t)
    <table class="ticket" cellspacing="0" cellpadding="0">
        <tr>
            <td class="band">
                <div class="kind">{{ __('tickets.ticket') }} · {{ __('tickets.of', ['n' => $i + 1, 'total' => $tickets->count()]) }}</div>
                <div class="brand">Even<span>TIC</span></div>
                <div class="title">{{ $title }}</div>
                <div class="meta">
                    {{ $date }}@if ($time) · {{ $time }}@endif<br>
                    {{ $event->venue_name }}@if ($event->city), {{ $event->city }}@endif
                </div>
                <table class="grid">
                    <tr>
                        <td colspan="2"><span class="cat">{{ $t['category'] }}</span></td>
                    </tr>
                    <tr>
                        <td><div class="label">{{ __('tickets.seat') }}</div><div class="value">{{ $t['seat'] ?: '—' }}</div></td>
                        <td><div class="label">{{ __('tickets.price') }}</div><div class="value">{{ $t['price'] > 0 ? number_format($t['price'], 0, ',', ' ').' FCFA' : __('tickets.free') }}</div></td>
                    </tr>
                    <tr>
                        <td><div class="label">{{ __('tickets.holder') }}</div><div class="value">{{ $t['holder'] }}</div></td>
                        <td><div class="label">{{ __('tickets.order') }}</div><div class="value">{{ $order->reference }}</div></td>
                    </tr>
                </table>
            </td>
            <td class="stub">
                <img class="qr" src="{{ $t['qr'] }}" alt="">
                <div class="code">{{ $t['code'] }}</div>
                @if ($event->organizer)
                    <div class="small">{{ __('tickets.organizer', ['name' => $event->organizer->name]) }}</div>
                @endif
            </td>
        </tr>
    </table>
@endforeach
<div class="notes">
    {{ __('tickets.how') }}<br>
    {{ __('tickets.keep') }}
</div>
</body>
</html>
