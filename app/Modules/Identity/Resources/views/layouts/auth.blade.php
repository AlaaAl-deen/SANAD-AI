<!doctype html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#0D9488">
    <script>document.documentElement.dataset.theme=localStorage.getItem('sanad-theme')||'light'</script>
    <title>@yield('title') | SANAD Care</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="auth-body">
    <a class="skip-link auth-skip-link" href="#auth-main">تجاوز إلى المحتوى</a>
    <main class="auth-layout" id="auth-main">
        <section class="auth-form-side">
            <div class="auth-mobile-brand">
                <div class="auth-brand-lockup"><span class="auth-brand-mark" aria-hidden="true">س</span><span dir="ltr">SANAD Care</span></div>
                <p>رعاية أقرب إلى أسرتك، بخطوات يومية أبسط.</p>
            </div>
            <div class="auth-form-wrap">@yield('content')</div>
            <p class="auth-footer"><span dir="ltr">SANAD Care</span> · سند كير، رعاية أسرية أكثر تنظيمًا</p>
        </section>
        <aside class="auth-brand-side" aria-label="عن سند">
            <div class="auth-brand-lockup"><span class="auth-brand-mark" aria-hidden="true">س</span><span dir="ltr">SANAD Care</span></div>
            <div class="auth-brand-heading"><span class="auth-eyebrow">@yield('eyebrow', 'رعاية أقرب إلى أسرتك')</span><h2>مساحة واحدة لمتابعة صحة من تحب</h2></div>
            <div class="auth-art" aria-hidden="true">
                <svg viewBox="0 0 440 360" fill="none"><rect x="38" y="42" width="364" height="276" rx="34" fill="var(--auth-art-card)"/><path d="M220 270s-91-53-91-121c0-31 21-54 50-54 20 0 34 11 41 28 8-17 22-28 42-28 29 0 50 23 50 54 0 68-92 121-92 121Z" fill="var(--auth-art-heart)"/><path d="M113 195h49l20-35 31 66 25-44h82" stroke="var(--auth-art-line)" stroke-width="9" stroke-linecap="round" stroke-linejoin="round"/><circle cx="93" cy="91" r="20" fill="#0D9488" opacity=".16"/><circle cx="357" cy="275" r="27" fill="#0D9488" opacity=".14"/></svg>
            </div>
            <p class="auth-brand-description">سند يساعد الأسرة على تنظيم الرعاية الصحية ومتابعة تفاصيلها اليومية بثقة واهتمام.</p>
            <span class="auth-brand-foot">معًا، لرعاية أفضل</span>
        </aside>
    </main>
</body>
</html>
