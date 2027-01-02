{{-- Event cancelled (App\Mail\EventCancelled). Inline styles and tables only, like the ticket e-mail. --}}
@php($c = app()->getLocale() === 'fr' ? ' :' : ':')
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{{ __('event_cancel.mail.subject', ['event' => $title]) }}</title>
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
            <p style="margin:0 0 10px;font-size:20px;font-weight:bold;color:#dc2626;">{{ __('event_cancel.mail.title') }}</p>
            <p style="margin:0 0 22px;font-size:15px;line-height:1.55;color:#4b4760;">{{ __('event_cancel.mail.intro', ['event' => $title]) }}</p>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background:#f5f3ff;border-radius:10px;">
                <tr><td style="padding:18px 20px;font-size:14px;line-height:1.8;color:#4b4760;">
                    <p style="margin:0 0 6px;font-size:18px;font-weight:bold;color:#1e0a45;text-decoration:line-through;">{{ $title }}</p>
                    @if ($date)<strong>{{ __('tickets.date') }}{{ $c }}</strong> {{ $date }}<br>@endif
                    <strong>{{ __('tickets.reference') }}{{ $c }}</strong> <span style="font-family:monospace;font-size:15px;color:#6d28d9;font-weight:bold;">{{ $order->reference }}</span><br>
                    <strong>{{ __('event_cancel.mail.paid') }}{{ $c }}</strong> {{ $amount }}
                </td></tr>
            </table>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin-top:16px;border-left:4px solid #dc2626;background:#fef2f2;border-radius:6px;">
                <tr><td style="padding:14px 16px;font-size:14px;line-height:1.55;color:#7f1d1d;">
                    <strong>{{ __('event_cancel.mail.reason') }}{{ $c }}</strong> {{ $reason }}
                </td></tr>
            </table>

            <p style="margin:20px 0 6px;font-size:14px;line-height:1.55;color:#4b4760;">{{ __('event_cancel.mail.void') }}</p>
            @if ($order->total > 0)
                <p style="margin:0 0 6px;font-size:14px;line-height:1.55;color:#4b4760;">{{ __('event_cancel.mail.refund', ['amount' => $amount, 'email' => $support]) }}</p>
            @endif
        </td>
    </tr>
    <tr>
        <td style="padding:18px 28px;background:#faf9ff;border-top:1px solid #ede9fe;font-size:12px;line-height:1.6;color:#6b6780;">
            {{ __('payout_mail.footer', ['support' => $support]) }}
        </td>
    </tr>
</table>
</td></tr>
</table>
</body>
</html>
