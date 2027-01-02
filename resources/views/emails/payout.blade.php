{{-- Payout e-mail (see App\Mail\PayoutUpdate). Inline styles and tables only, like the ticket e-mail. --}}
@php($c = app()->getLocale() === 'fr' ? ' :' : ':')
@php($k = "payout_mail.$status")
@php($accent = ['requested' => '#6d28d9', 'approved' => '#2563eb', 'paid' => '#059669', 'rejected' => '#dc2626'][$status])
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{{ __("$k.subject", $params) }}</title>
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
            <p style="margin:0 0 10px;font-size:20px;font-weight:bold;color:{{ $accent }};">{{ __("$k.title", $params) }}</p>
            <p style="margin:0 0 22px;font-size:15px;line-height:1.55;color:#4b4760;">{{ __("$k.intro", $params) }}</p>

            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background:#f5f3ff;border-radius:10px;">
                <tr><td style="padding:18px 20px;font-size:14px;line-height:1.8;color:#4b4760;">
                    <strong>{{ __('payout_mail.reference') }}{{ $c }}</strong> <span style="font-family:monospace;font-size:15px;color:#6d28d9;font-weight:bold;">{{ $payout->reference }}</span><br>
                    @if ($status === 'requested')
                        <strong>{{ __('payout_mail.organizer') }}{{ $c }}</strong> {{ $params['organizer'] }}<br>
                    @endif
                    <strong>{{ __('payout_mail.amount') }}{{ $c }}</strong> <span style="font-size:16px;font-weight:bold;color:#1e0a45;">{{ $params['amount'] }}</span><br>
                    <strong>{{ __('payout_mail.method') }}{{ $c }}</strong> {{ $method }}@if ($account) ({{ $account }})@endif<br>
                    @if ($status === 'paid' && $payout->transaction_ref)
                        <strong>{{ __('payout_mail.transfer') }}{{ $c }}</strong> <span style="font-family:monospace;">{{ $payout->transaction_ref }}</span><br>
                    @endif
                </td></tr>
            </table>

            @if ($status === 'rejected' && $payout->admin_note)
                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin-top:16px;border-left:4px solid #dc2626;background:#fef2f2;border-radius:6px;">
                    <tr><td style="padding:14px 16px;font-size:14px;line-height:1.55;color:#7f1d1d;">
                        <strong>{{ __('payout_mail.reason') }}{{ $c }}</strong> {{ $payout->admin_note }}
                    </td></tr>
                </table>
            @endif

            @if (__("$k.next") !== "$k.next")
                <p style="margin:20px 0 0;font-size:14px;line-height:1.55;color:#4b4760;">{{ __("$k.next", $params) }}</p>
            @endif

            <table role="presentation" cellspacing="0" cellpadding="0" style="margin:26px auto 6px;">
                <tr><td align="center" style="background:#6d28d9;border-radius:8px;">
                    <a href="{{ $url }}" style="display:inline-block;padding:13px 26px;font-size:15px;font-weight:bold;color:#ffffff;text-decoration:none;">{{ __("$k.button") }}</a>
                </td></tr>
            </table>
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
