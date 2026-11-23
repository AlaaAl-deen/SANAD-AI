@extends('identity::layouts.auth')

@section('title', 'إنشاء كلمة مرور')
@section('eyebrow', 'تم التحقق من بريدك')
@section('content')
    <div class="auth-heading"><span class="auth-kicker">أكمل إعداد حسابك</span><h1>أنشئ كلمة المرور</h1><p>تم تأكيد بريدك الإلكتروني. أنشئ كلمة مرور ثم أكدها لإكمال التسجيل.</p><p class="auth-hint">الحد الأدنى 8 أحرف، ويمكن أن تتضمن كلمة المرور مسافات ورموزًا وأحرفًا بلغات مختلفة.</p></div>
    @if ($errors->any())<div class="auth-alert auth-alert--error" role="alert">{{ $errors->first() }}</div>@endif
    <form class="auth-form" method="POST" action="{{ route('identity.registration.password.store') }}">@csrf
        <div class="auth-field"><label for="setup-password">كلمة المرور</label><input id="setup-password" name="password" type="password" autocomplete="new-password" required @error('password') aria-invalid="true" aria-describedby="setup-password-error" @enderror>@error('password')<p class="auth-field-error" id="setup-password-error">{{ $message }}</p>@enderror</div>
        <div class="auth-field"><label for="setup-password-confirmation">تأكيد كلمة المرور</label><input id="setup-password-confirmation" name="password_confirmation" type="password" autocomplete="new-password" required @error('password_confirmation') aria-invalid="true" aria-describedby="setup-password-confirmation-error" @enderror>@error('password_confirmation')<p class="auth-field-error" id="setup-password-confirmation-error">{{ $message }}</p>@enderror</div>
        <button class="auth-primary-button" type="submit">إنشاء الحساب</button>
    </form>
@endsection
