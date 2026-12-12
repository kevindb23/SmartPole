@extends('layouts.guest')
@section('title', 'Verification link')
@section('content')
@if($reason === 'used')
<h1>Already verified</h1>
<p>This email address is already verified, so this link has been used. You can sign in.</p>
<p><a class="btn" href="{{ route('login') }}"><x-icon name="login"/>Sign in</a></p>
@else
<h1>This link does not work</h1>
<p>The verification link is invalid, has expired (links last {{ config('signage.verification.link_ttl_minutes') }} minutes) or was changed. Sign in and press <strong>Resend email</strong> on the verification page to get a new code and link.</p>
<p><a class="btn" href="{{ route('verification.notice') }}"><x-icon name="arrow-right"/>Go to verification</a></p>
@endif
@endsection
