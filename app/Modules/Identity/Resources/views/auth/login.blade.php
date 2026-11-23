@extends('identity::layouts.auth')

@section('title', 'تسجيل الدخول')
@section('eyebrow', 'مرحبًا بعودتك')
@section('content')
    <div class="auth-heading"><span class="auth-kicker">حسابك في سند</span><h1>سجّل الدخول</h1><p>أدخل بيانات حسابك لمتابعة مساحة الرعاية الخاصة بك.</p></div>
    @if (session('status'))<p class="auth-alert auth-alert--success" role="status">{{ session('status') }}</p>@endif
    @if ($errors->any())<div class="auth-alert auth-alert--error" role="alert">{{ $errors->first() }}</div>@endif
    <form class="auth-form" method="POST" action="{{ route('identity.login.store') }}">
        @csrf
        <div class="auth-field"><label for="login-email">البريد الإلكتروني</label><input id="login-email" name="email" type="email" autocomplete="email" required value="{{ old('email') }}" @error('email') aria-invalid="true" aria-describedby="login-email-error" @enderror>@error('email')<p class="auth-field-error" id="login-email-error">{{ $message }}</p>@enderror</div>
        <div class="auth-field"><label for="login-password">كلمة المرور</label><input id="login-password" name="password" type="password" autocomplete="current-password" required @error('password') aria-invalid="true" aria-describedby="login-password-error" @enderror>@error('password')<p class="auth-field-error" id="login-password-error">{{ $message }}</p>@enderror</div>
        <button class="auth-primary-button" type="submit">تسجيل الدخول</button>
    </form>
    <div class="auth-links"><a href="{{ route('identity.password.request') }}">نسيت كلمة المرور؟</a><a href="{{ route('identity.register') }}">إنشاء حساب جديد</a></div>
@endsection
