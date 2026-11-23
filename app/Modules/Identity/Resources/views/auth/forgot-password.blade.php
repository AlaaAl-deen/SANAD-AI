@extends('identity::layouts.auth')

@section('title', 'استعادة كلمة المرور')
@section('eyebrow', 'نساعدك على استعادة الوصول')
@section('content')
    <div class="auth-heading"><span class="auth-kicker">استعادة الحساب</span><h1>نسيت كلمة المرور؟</h1><p>أدخل بريدك الإلكتروني لطلب تعليمات إعادة تعيين كلمة المرور.</p></div>
    @if (session('status'))<p class="auth-alert auth-alert--success" role="status">{{ session('status') }}</p>@endif
    @if ($errors->any())<div class="auth-alert auth-alert--error" role="alert">{{ $errors->first() }}</div>@endif
    <form class="auth-form" method="POST" action="{{ route('identity.password.email') }}">@csrf
        <div class="auth-field"><label for="forgot-email">البريد الإلكتروني</label><input id="forgot-email" name="email" type="email" autocomplete="email" required value="{{ old('email') }}" @error('email') aria-invalid="true" aria-describedby="forgot-email-error" @enderror>@error('email')<p class="auth-field-error" id="forgot-email-error">{{ $message }}</p>@enderror</div>
        <button class="auth-primary-button" type="submit">طلب تعليمات الاستعادة</button>
    </form>
    <p class="auth-inline-link"><a href="{{ route('identity.login') }}">العودة إلى تسجيل الدخول</a></p>
@endsection
