@extends('identity::layouts.auth')

@section('title', 'تأكيد البريد الإلكتروني')
@section('eyebrow', 'تأكيد آمن')
@section('content')
    <div class="auth-heading"><span class="auth-state-icon" aria-hidden="true">✓</span><span class="auth-kicker">بريدك الإلكتروني جاهز للتأكيد</span><h1>أكد بريدك الإلكتروني</h1><p>تابع لتأكيد أنك فتحت رابط التحقق، ثم انتقل إلى إعداد كلمة المرور.</p></div>
    <form class="auth-form" method="POST" action="{{ route('identity.verification.confirm', ['token' => $token]) }}">
        @csrf
        <button class="auth-primary-button" type="submit">تأكيد البريد والمتابعة</button>
    </form>
@endsection
