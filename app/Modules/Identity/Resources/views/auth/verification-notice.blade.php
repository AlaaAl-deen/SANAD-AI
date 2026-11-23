@extends('identity::layouts.auth')

@section('title', 'تحقق من بريدك')
@section('eyebrow', 'خطوتك التالية')
@section('content')
    <div class="auth-heading"><span class="auth-state-icon" aria-hidden="true">✓</span><span class="auth-kicker">تم استلام طلبك</span><h1>تحقق من بريدك الإلكتروني</h1></div>
    <div class="auth-alert auth-alert--info" role="status">{{ session('status', 'إذا كان بالإمكان تسجيل هذا العنوان، فستُرسل إليه التعليمات قريبًا.') }}</div>
    <p class="auth-description">افتح رسالة التحقق واتبع الرابط لتأكيد بريدك، ثم أنشئ كلمة المرور لإكمال التسجيل.</p>
    <a class="auth-secondary-button" href="{{ route('identity.register') }}">العودة إلى التسجيل</a>
@endsection
