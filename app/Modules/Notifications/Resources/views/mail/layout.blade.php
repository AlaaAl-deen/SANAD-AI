<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light">
    <title>@yield('title')</title>
</head>
<body style="margin:0;padding:0;background-color:#f4f5f7;">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background-color:#f4f5f7;padding:24px 12px;">
        <tr>
            <td align="center">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;background-color:#ffffff;border:1px solid #e2e5ea;border-radius:8px;">
                    <tr>
                        <td style="padding:28px 28px 8px 28px;font-family:Arial,Helvetica,sans-serif;font-size:18px;font-weight:bold;color:#111827;">
                            {{ config('app.name') }}
                        </td>
                    </tr>
                    <tr>
                        <td style="padding:0 28px 28px 28px;font-family:Arial,Helvetica,sans-serif;font-size:15px;line-height:1.6;color:#1f2937;">
                            <h1 style="margin:8px 0 16px 0;font-size:20px;line-height:1.3;color:#111827;">@yield('heading')</h1>

                            @yield('content')

                            <p style="margin:20px 0 0 0;padding-top:16px;border-top:1px solid #e2e5ea;font-size:13px;color:#4b5563;">
                                {{ $expiryStatement }}
                            </p>
                        </td>
                    </tr>
                </table>
                <p style="max-width:560px;margin:16px auto 0 auto;font-family:Arial,Helvetica,sans-serif;font-size:12px;line-height:1.5;color:#6b7280;text-align:center;">
                    This is an automated message from {{ config('app.name') }}. Please do not reply.
                </p>
            </td>
        </tr>
    </table>
</body>
</html>
