{{-- Contact form message for the super admins (App\Mail\ContactReceived). --}}
@php($c = app()->getLocale() === 'fr' ? ' :' : ':')
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>{{ __('admin.content.mail_title') }}</title></head>
<body style="margin:0;padding:0;background:#f5f3ff;font-family:Arial,Helvetica,sans-serif;color:#1f1b2e;">
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background:#f5f3ff;">
<tr><td align="center" style="padding:24px 12px;">
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:600px;background:#ffffff;border-radius:14px;overflow:hidden;">
    <tr><td style="background:#1e0a45;padding:22px 28px;"><span style="font-size:22px;font-weight:bold;color:#ffffff;">Even<span style="color:#c084fc;">TIC</span></span></td></tr>
    <tr><td style="padding:28px;">
        <p style="margin:0 0 16px;font-size:20px;font-weight:bold;color:#6d28d9;">{{ __('admin.content.mail_title') }}</p>
        <p style="margin:0 0 16px;font-size:14px;line-height:1.8;color:#4b4760;">
            <strong>{{ __('admin.content.mail_from') }}{{ $c }}</strong> {{ $m->name }} &lt;{{ $m->email }}&gt;@if ($m->phone) · {{ $m->phone }}@endif<br>
            @if ($m->subject)<strong>{{ __('admin.content.mail_about') }}{{ $c }}</strong> {{ $m->subject }}@endif
        </p>
        <div style="padding:16px 18px;background:#f5f3ff;border-radius:10px;font-size:15px;line-height:1.6;white-space:pre-line;">{{ $m->message }}</div>
        <p style="margin:18px 0 0;font-size:13px;color:#6b6780;">{{ __('admin.content.mail_reply') }}</p>
        <table role="presentation" cellspacing="0" cellpadding="0" style="margin:22px auto 0;"><tr><td align="center" style="background:#6d28d9;border-radius:8px;">
            <a href="{{ $url }}" style="display:inline-block;padding:12px 24px;font-size:14px;font-weight:bold;color:#ffffff;text-decoration:none;">{{ __('admin.content.mail_button') }}</a>
        </td></tr></table>
    </td></tr>
</table>
</td></tr>
</table>
</body>
</html>
