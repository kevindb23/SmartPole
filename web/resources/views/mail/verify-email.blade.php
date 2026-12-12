<!DOCTYPE html>
<html lang="en">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"></head>
<body style="margin:0;padding:24px;background:#f1f2f0;font-family:Arial,Helvetica,sans-serif;font-size:16px;color:#1c2125;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td align="center">
<table role="presentation" width="520" cellpadding="0" cellspacing="0" style="max-width:520px;width:100%;background:#ffffff;border:1px solid #d3d7d9;">
<tr><td style="padding:24px;">
<p style="margin:0 0 16px;font-size:20px;font-weight:bold;">{{ config('app.name') }}</p>
<p style="margin:0 0 16px;">Hello {{ $user->name }}, confirm your email address to finish creating your account.</p>
<p style="margin:0 0 4px;">Your verification code:</p>
<p style="margin:0 0 16px;font-size:36px;font-weight:bold;letter-spacing:8px;font-family:Consolas,Menlo,monospace;">{{ $code }}</p>
<p style="margin:0 0 16px;">The code is valid for {{ $codeMinutes }} minutes. Enter it on the verification page.</p>
<p style="margin:0 0 16px;">Or open this link (valid for {{ $linkMinutes }} minutes):</p>
<p style="margin:0 0 16px;"><a href="{{ $link }}" style="display:inline-block;padding:10px 18px;background:#0b6a5e;color:#ffffff;text-decoration:none;">Verify my email</a></p>
<p style="margin:0 0 16px;font-size:14px;color:#5d666c;word-break:break-all;">If the button does not work, copy this address into your browser:<br>{{ $link }}</p>
<p style="margin:0;font-size:14px;color:#5d666c;">If you did not create an account, you can ignore this email.</p>
</td></tr></table>
</td></tr></table>
</body>
</html>
