@extends('identity::layouts.auth')

@section('title', 'إنشاء حساب')
@section('eyebrow', 'خطوة أولى بسيطة')
@section('content')
    <div class="auth-heading"><span class="auth-kicker">ابدأ رحلتك مع سند</span><h1>أنشئ حسابك</h1><p>أدخل بريدك الإلكتروني أولًا. بعد تأكيده ستتمكن من إنشاء كلمة المرور.</p></div>
    @if ($errors->any())<div class="auth-alert auth-alert--error" role="alert">{{ $errors->first() }}</div>@endif
    <form class="auth-form" method="POST" action="{{ route('identity.register.store') }}">
        @csrf
        <div class="auth-field"><label for="register-email">البريد الإلكتروني</label><input id="register-email" name="email" type="email" autocomplete="email" required value="{{ old('email') }}" @error('email') aria-invalid="true" aria-describedby="register-email-error" @enderror>@error('email')<p class="auth-field-error" id="register-email-error">{{ $message }}</p>@enderror</div>
        <button class="auth-primary-button" type="submit">متابعة عبر البريد الإلكتروني</button>
    </form>
    <p class="auth-inline-link">لديك حساب بالفعل؟ <a href="{{ route('identity.login') }}">سجّل الدخول</a></p>
@endsection
