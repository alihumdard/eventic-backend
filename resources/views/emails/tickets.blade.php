{{-- E-ticket e-mail (layout N4). Inline styles and tables only: mail clients ignore most CSS. --}}
@php($fcfa = fn (int $n) => number_format($n, 0, ',', ' ').' FCFA')
@php($c = app()->getLocale() === 'fr' ? ' :' : ':')
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{{ __('tickets.subject', ['event' => $title]) }}</title>
</head>
<body style="margin:0;padding:0;background:#f5f3ff;font-family:Arial,Helvetica,sans-serif;color:#1f1b2e;">
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background:#f5f3ff;">
<tr><td align="center" style="padding:24px 12px;">
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:600px;background:#ffffff;border-radius:14px;overflow:hidden;">
    <tr>
        <td style="background:#1e0a45;padding:22px 28px;">
            <span style="font-size:22px;font-weight:bold;color:#ffffff;">Even<span style="color:#c084fc;">TIC</span></span>
        </td>
    </tr>
    <tr>
        <td style="padding:28px;">
            <p style="margin:0 0 12px;font-size:16px;">{{ __('tickets.hello', ['name' => $order->buyer_name]) }}</p>
            <p style="margin:0 0 22px;font-size:15px;line-height:1.55;color:#4b4760;">{{ __('tickets.intro') }}</p>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background:#f5f3ff;border-radius:10px;">
                <tr><td style="padding:18px 20px;">
                    <p style="margin:0 0 10px;font-size:18px;font-weight:bold;color:#1e0a45;">{{ $title }}</p>
                    <p style="margin:0;font-size:14px;line-height:1.7;color:#4b4760;">
                        <strong>{{ __('tickets.date') }}{{ $c }}</strong> {{ $date }}@if ($time) · {{ $time }}@endif<br>
                        <strong>{{ __('tickets.venue') }}{{ $c }}</strong> {{ $order->event->venue_name }}@if ($order->event->city), {{ $order->event->city }}@endif<br>
                        <strong>{{ __('tickets.reference') }}{{ $c }}</strong> <span style="font-family:monospace;font-size:15px;color:#6d28d9;font-weight:bold;">{{ $order->reference }}</span>
                    </p>
                </td></tr>
            </table>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin-top:20px;font-size:14px;">
                <tr><td colspan="2" style="padding:0 0 8px;font-weight:bold;color:#1e0a45;">{{ __('tickets.tickets') }}</td></tr>
                @foreach ($order->items as $item)
                    <tr>
                        <td style="padding:6px 0;border-top:1px solid #ede9fe;color:#4b4760;">{{ $item->ticketCategory?->name }} × {{ $item->quantity }}</td>
                        <td align="right" style="padding:6px 0;border-top:1px solid #ede9fe;">{{ $fcfa($item->line_total) }}</td>
                    </tr>
                @endforeach
                <tr>
                    <td style="padding:10px 0 0;border-top:2px solid #ede9fe;font-weight:bold;">{{ __('tickets.total') }}</td>
                    <td align="right" style="padding:10px 0 0;border-top:2px solid #ede9fe;font-weight:bold;font-size:16px;color:#6d28d9;">{{ $order->total > 0 ? $fcfa($order->total) : __('tickets.free') }}</td>
                </tr>
                @if ($provider)
                    <tr><td colspan="2" style="padding:4px 0 0;font-size:13px;color:#6b6780;">{{ __('tickets.payment') }}{{ $c }} {{ $provider }}</td></tr>
                @endif
            </table>

            <table role="presentation" cellspacing="0" cellpadding="0" style="margin:26px auto 6px;">
                <tr><td align="center" style="background:#6d28d9;border-radius:8px;">
                    <a href="{{ $url }}" style="display:inline-block;padding:13px 26px;font-size:15px;font-weight:bold;color:#ffffff;text-decoration:none;">{{ __('tickets.view') }}</a>
                </td></tr>
            </table>

            <p style="margin:22px 0 6px;font-size:13px;line-height:1.55;color:#4b4760;">{{ __('tickets.how') }}</p>
            <p style="margin:0 0 6px;font-size:13px;line-height:1.55;color:#4b4760;">{{ __('tickets.keep') }}</p>
            <p style="margin:0;font-size:13px;line-height:1.55;color:#4b4760;">{{ __('tickets.help', ['email' => $support]) }}</p>
        </td>
    </tr>
    <tr>
        <td style="padding:16px 28px;background:#faf8ff;font-size:12px;color:#8a85a0;border-top:1px solid #ede9fe;">{{ __('tickets.footer') }}</td>
    </tr>
</table>
</td></tr>
</table>
</body>
</html>
