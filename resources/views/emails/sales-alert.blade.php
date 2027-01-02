{{-- Sales milestone e-mail (see App\Mail\SalesAlert). Inline styles and tables only, like the other e-mails. --}}
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{{ $text['title'] }}</title>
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
            <p style="margin:0 0 6px;font-size:13px;color:#6d28d9;font-weight:bold;text-transform:uppercase;letter-spacing:.04em;">{{ $eventTitle }}</p>
            <p style="margin:0 0 12px;font-size:20px;font-weight:bold;color:#059669;">{{ $text['title'] }}</p>
            <p style="margin:0 0 24px;font-size:15px;line-height:1.55;color:#4b4760;">{{ $text['body'] }}</p>
            <table role="presentation" cellspacing="0" cellpadding="0"><tr><td style="border-radius:10px;background:#6d28d9;">
                <a href="{{ $url }}" style="display:inline-block;padding:12px 22px;font-size:15px;font-weight:bold;color:#ffffff;text-decoration:none;">{{ __('sales_alert.button') }}</a>
            </td></tr></table>
            <p style="margin:26px 0 0;font-size:12px;line-height:1.5;color:#8a85a0;">{{ __('sales_alert.prefs') }} <a href="{{ $prefsUrl }}" style="color:#6d28d9;">{{ __('sales_alert.prefs_link') }}</a></p>
        </td>
    </tr>
</table>
</td></tr>
</table>
</body>
</html>
