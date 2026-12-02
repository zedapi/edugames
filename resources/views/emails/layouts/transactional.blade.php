@php
    $resolvedLocale = str_replace('_', '-', $locale ?? app()->getLocale());
    $resolvedAppName = $appName ?? config('app.name', 'EduGames.uz');
    $resolvedLogoWidth = max(120, (int) ($logoWidth ?? 160));
    $resolvedLogoUrl = $logoUrl ?? \App\Support\BrandAssets::logoWhiteUrl();
    $resolvedLogoBUrl = \App\Support\BrandAssets::logoBlackUrl();
    $headerStyle = $headerStyle ?? 'blue';
@endphp

<!DOCTYPE html>
<html lang="{{ $resolvedLocale }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light dark">
    <meta name="supported-color-schemes" content="light dark">
    <title>{{ $subject }}</title>
</head>
<body style="margin:0;padding:0;background-color:#edf4ff;font-family:Onest,'Segoe UI',Arial,sans-serif;color:#0f172a;">
    <span style="display:none!important;visibility:hidden;opacity:0;color:transparent;height:0;width:0;overflow:hidden;mso-hide:all;">{{ $preheader ?? $subject }}{{ str_repeat("​ ", 60) }}</span>

    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background-color:#edf4ff;margin:0;padding:24px 0;">
        <tr>
            <td align="center" style="padding:0 12px;">
                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:600px;width:100%;margin:0 auto;">

                    @if ($headerStyle === 'light')
                        {{-- Light header: white card, dark logo, left-aligned --}}
                        <tr>
                            <td style="font-family:Onest,'Segoe UI',Arial,sans-serif;background-color:#ffffff;border-radius:32px 32px 0 0;padding:22px 28px 16px;text-align:left;border-left:1px solid #e2eeff;border-right:1px solid #e2eeff;border-top:1px solid #e2eeff;">
                                <img src="{{ $resolvedLogoBUrl }}" width="{{ $resolvedLogoWidth }}" alt="{{ $resolvedAppName }}"
                                    style="display:block;width:{{ $resolvedLogoWidth }}px;max-width:100%;height:auto;border:0;outline:none;text-decoration:none;">
                            </td>
                        </tr>
                        <tr>
                            <td style="font-family:Onest,'Segoe UI',Arial,sans-serif;background-color:#ffffff;border-left:1px solid #e2eeff;border-right:1px solid #e2eeff;border-bottom:1px solid #e2eeff;border-radius:0 0 32px 32px;box-shadow:0 22px 52px rgba(15,23,42,0.08);padding:0 24px 28px;">
                                @yield('email-content')
                            </td>
                        </tr>
                    @else
                        @php
                            $hBg = $headerStyle === 'purple'
                                ? 'background-color:#7c3aed;background-image:linear-gradient(135deg,#5b21b6 0%,#7c3aed 55%,#a78bfa 100%);'
                                : 'background-color:#2563eb;background-image:linear-gradient(135deg,#1d4ed8 0%,#2563eb 55%,#60a5fa 100%);';
                        @endphp
                        <tr>
                            <td style="{{ $hBg }}border-radius:32px 32px 0 0;padding:26px 28px 22px;text-align:center;">
                                <img src="{{ $resolvedLogoUrl }}" width="{{ $resolvedLogoWidth }}" alt="{{ $resolvedAppName }}"
                                    style="display:block;width:{{ $resolvedLogoWidth }}px;max-width:100%;height:auto;margin:0 auto;border:0;outline:none;text-decoration:none;">
                                @yield('email-header-extra')
                                @if (!empty($headerCaption) && $headerStyle !== 'purple')
                                    <div style="margin-top:14px;">
                                        <span style="display:inline-block;padding:7px 14px;border-radius:999px;background:rgba(255,255,255,0.16);color:#eff6ff;font-size:12px;line-height:1.3;font-weight:700;letter-spacing:0.04em;">{{ $headerCaption }}</span>
                                    </div>
                                @endif
                            </td>
                        </tr>
                        <tr>
                            <td style="font-family:Onest,'Segoe UI',Arial,sans-serif;background-color:#ffffff;border:1px solid #dbe7ff;border-top:none;border-radius:0 0 32px 32px;box-shadow:0 22px 52px rgba(15,23,42,0.08);padding:28px 24px 26px;">
                                @yield('email-content')
                            </td>
                        </tr>
                    @endif

                    <tr>
                        <td style="font-family:Onest,'Segoe UI',Arial,sans-serif;padding:18px 10px 0;color:#64748b;font-size:12px;line-height:1.7;text-align:center;">
                            {{ $footerText ?? $resolvedAppName }}
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
