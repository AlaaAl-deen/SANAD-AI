@extends('identity::layouts.auth')

@section('title', 'اختيار كلمة مرور جديدة')
@section('eyebrow', 'استعادة آمنة')
@section('content')
    <div class="auth-heading"><span class="auth-kicker">أعد تعيين كلمة المرور</span><h1>اختر كلمة مرور جديدة</h1><p>أدخل بريد الحساب وكلمة المرور الجديدة لتأكيد طلب الاستعادة.</p></div>
    @if ($errors->any())<div class="auth-alert auth-alert--error" role="alert">{{ $errors->first() }}</div>@endif
    <form class="auth-form" method="POST" action="{{ route('identity.password.update', ['token' => $token]) }}">@csrf
        <div class="auth-field"><label for="reset-email">البريد الإلكتروني</label><input id="reset-email" name="email" type="email" autocomplete="email" required value="{{ old('email') }}" @error('email') aria-invalid="true" aria-describedby="reset-email-error" @enderror>@error('email')<p class="auth-field-error" id="reset-email-error">{{ $message }}</p>@enderror</div>
        <div class="auth-field"><label for="reset-password">كلمة المرور الجديدة</label><input id="reset-password" name="password" type="password" autocomplete="new-password" required @error('password') aria-invalid="true" aria-describedby="reset-password-error" @enderror>@error('password')<p class="auth-field-error" id="reset-password-error">{{ $message }}</p>@enderror</div>
        <div class="auth-field"><label for="reset-password-confirmation">تأكيد كلمة المرور</label><input id="reset-password-confirmation" name="password_confirmation" type="password" autocomplete="new-password" required @error('password_confirmation') aria-invalid="true" aria-describedby="reset-password-confirmation-error" @enderror>@error('password_confirmation')<p class="auth-field-error" id="reset-password-confirmation-error">{{ $message }}</p>@enderror</div>
        <button class="auth-primary-button" type="submit">إعادة تعيين كلمة المرور</button>
    </form>
@endsection
