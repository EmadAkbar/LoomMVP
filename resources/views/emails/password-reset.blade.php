<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="x-apple-disable-message-reformatting">
    <title>Reset your password</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:ital,opsz,wght@0,14..32,100..900;1,14..32,100..900&display=swap" rel="stylesheet">
</head>
<body style="margin:0; padding:0; background-color:#f4f7fb; color:#172033; font-family:Inter, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif;">
    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="width:100%; background-color:#f4f7fb;">
        <tr>
            <td align="center" style="padding:32px 16px;">
                <table role="presentation" width="600" cellspacing="0" cellpadding="0" border="0" style="width:100%; max-width:600px;">
                    <tr>
                        <td style="background-color:#ffffff; border-radius:16px; overflow:hidden; box-shadow:0 4px 16px rgba(23,32,51,0.08);">
                            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0">
                                <tr>
                                    <td bgcolor="#6B4EFC" style="padding:30px 32px 26px; background-color:#6B4EFC; background:linear-gradient(135deg,#8B6CFF 0%,#5E3FE0 100%); text-align:center;">
                                        <img src="{{ asset('images/clipnudge-logo-white.png') }}" alt="ClipNudge" width="220" style="display:block; margin:0 auto 10px;">
                                        <h1 style="margin:0; color:#ffffff; font-size:28px; line-height:34px; font-weight:700;">Reset your password</h1>
                                    </td>
                                </tr>
                                <tr>
                                    <td style="padding:30px 32px 32px;">
                                        <p style="margin:0 0 16px; color:#172033; font-size:16px; line-height:24px;">Hi {{ $user->name }},</p>
                                        <p style="margin:0 0 24px; color:#4b5870; font-size:16px; line-height:24px;">We received a request to reset the password for your {{ config('app.name', 'ClipNudge') }} account. Click the button below to choose a new one.</p>

                                        <table role="presentation" cellspacing="0" cellpadding="0" border="0" align="center" style="margin:0 auto 24px;">
                                            <tr>
                                                <td align="center" bgcolor="#6B4EFC" style="border-radius:10px; background-color:#6B4EFC;">
                                                    <a href="{{ $resetUrl }}" target="_blank" style="display:inline-block; padding:14px 32px; color:#ffffff; font-size:16px; line-height:20px; font-weight:700; text-decoration:none; border-radius:10px;">Reset password</a>
                                                </td>
                                            </tr>
                                        </table>

                                        <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="border:1px solid #e5eaf2; border-radius:10px;">
                                            <tr>
                                                <td style="padding:16px 18px; border-bottom:1px solid #e5eaf2; background-color:#f8faff;">
                                                    <p style="margin:0 0 4px; color:#77839a; font-size:12px; font-weight:700; letter-spacing:0.5px; text-transform:uppercase;">Link expires</p>
                                                    <p style="margin:0; color:#172033; font-size:15px; line-height:22px; font-weight:700;">In {{ $expiresInMinutes }} minutes</p>
                                                </td>
                                            </tr>
                                            <tr>
                                                <td style="padding:14px 18px;">
                                                    <p style="margin:0 0 4px; color:#77839a; font-size:12px; font-weight:700; letter-spacing:0.5px; text-transform:uppercase;">Button not working?</p>
                                                    <p style="margin:0 0 6px; color:#4b5870; font-size:13px; line-height:20px;">Copy and paste this link into your browser:</p>
                                                    <p style="margin:0; color:#5E3FE0; font-family:Consolas, Monaco, monospace; font-size:13px; line-height:20px; word-break:break-all;"><a href="{{ $resetUrl }}" target="_blank" style="color:#5E3FE0; text-decoration:underline;">{{ $resetUrl }}</a></p>
                                                </td>
                                            </tr>
                                        </table>

                                        <p style="margin:24px 0 0; color:#77839a; font-size:13px; line-height:20px;">If you didn't ask to reset your password, you can ignore this email. Your password won't change.</p>
                                    </td>
                                </tr>
                            </table>
                        </td>
                    </tr>
                    <tr>
                        <td align="center" style="padding:22px 16px 0; color:#8a95a8; font-size:12px; line-height:18px;">{{ config('app.name', 'ClipNudge') }} by Vibrant Media<br>Browser-native screen recording</td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
