<!doctype html>
<html lang="{{ $locale }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ __('contact.email.subject', ['name' => $senderName], $locale) }}</title>
</head>
<body style="margin:0;padding:24px;background:#f1f5f9;font-family:'Segoe UI',Arial,sans-serif;color:#0f172a;">
    <table role="presentation" width="100%" cellspacing="0" cellpadding="0">
        <tr>
            <td align="center">
                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:560px;background:#ffffff;border-radius:16px;overflow:hidden;border:1px solid #e2e8f0;">
                    <tr>
                        <td style="padding:20px 24px;background:#2563eb;color:#ffffff;font-size:16px;font-weight:700;">
                            {{ __('contact.email.heading', [], $locale) }}
                        </td>
                    </tr>
                    <tr>
                        <td style="padding:22px 24px;">
                            <p style="margin:0 0 4px;font-size:12px;color:#64748b;text-transform:uppercase;letter-spacing:0.05em;">{{ __('contact.form.name', [], $locale) }}</p>
                            <p style="margin:0 0 16px;font-size:15px;font-weight:600;">{{ $senderName }}</p>

                            <p style="margin:0 0 4px;font-size:12px;color:#64748b;text-transform:uppercase;letter-spacing:0.05em;">{{ __('contact.form.email', [], $locale) }}</p>
                            <p style="margin:0 0 16px;font-size:15px;font-weight:600;"><a href="mailto:{{ $senderEmail }}" style="color:#2563eb;text-decoration:none;">{{ $senderEmail }}</a></p>

                            <p style="margin:0 0 4px;font-size:12px;color:#64748b;text-transform:uppercase;letter-spacing:0.05em;">{{ __('contact.form.message', [], $locale) }}</p>
                            <p style="margin:0;font-size:15px;line-height:1.6;white-space:pre-line;">{{ $body }}</p>

                            @if ($clientIp !== '')
                                <p style="margin:20px 0 0;font-size:12px;color:#94a3b8;">IP: {{ $clientIp }}</p>
                            @endif
                        </td>
                    </tr>
                </table>
                <p style="margin:16px 0 0;font-size:12px;color:#94a3b8;">EduGames.uz</p>
            </td>
        </tr>
    </table>
</body>
</html>
