{!! config("app.name") !!}

Hello {!! $user->name !!}, confirm your email address to finish creating your account.

Your verification code: {{ $code }}
The code is valid for {{ $codeMinutes }} minutes. Enter it on the verification page.

Or open this link (valid for {{ $linkMinutes }} minutes):
{!! $link !!}

If you did not create an account, you can ignore this email.
