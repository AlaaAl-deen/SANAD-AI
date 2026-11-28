@php
    $isAuthenticated = auth()->check();
    $accountDestination = $isAuthenticated ? route('identity.home') : route('identity.login');
    $accountActionLabel = $isAuthenticated ? 'لوحة التحكم' : 'تسجيل الدخول';
    $registrationDestination = $isAuthenticated ? route('identity.home') : route('identity.register');
    $registrationActionLabel = $isAuthenticated ? 'لوحة التحكم' : 'إنشاء حساب';
@endphp
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="#0D9488">
    <meta name="description" content="سند كير منصة لمتابعة الرعاية الصحية المنزلية وتنظيمها مع العائلة.">
    <link rel="manifest" href="/manifest.webmanifest">
    <link rel="icon" href="/icons/sanad-192.svg" type="image/svg+xml">
    <link rel="apple-touch-icon" href="/icons/sanad-192.png">
    <title>سند كير | رعاية صحية منزلية منظمة</title>
    <script>document.documentElement.dataset.theme=localStorage.getItem('sanad-theme')||(matchMedia('(prefers-color-scheme: dark)').matches?'dark':'light')</script>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body>
    <a class="skip-link" href="#main-content">تجاوز إلى المحتوى</a>
    <header class="site-header">
        <nav class="container nav" aria-label="التنقل الرئيسي">
            <a class="brand" href="/" aria-label="SANAD Care، الرئيسية">
                <svg class="brand-mark" viewBox="0 0 48 48" aria-hidden="true"><rect width="48" height="48" rx="14" fill="#0D9488"/><path fill="#E6F5F2" d="M24 8C16 8 10 14 10 22c0 12 14 20 14 20s14-8 14-20C38 14 32 8 24 8Zm0 18a6 6 0 1 1 0-12 6 6 0 0 1 0 12Z"/><path fill="#fff" d="M21 17h6v4h4v6h-4v4h-6v-4h-4v-6h4v-4Z"/></svg>
                <span dir="ltr">SANAD Care</span>
            </a>
            <div class="nav-links">
                <a class="nav-link" href="#main-content">الرئيسية</a><a class="nav-link" href="#about">عن سند</a><a class="nav-link" href="#features">المميزات</a>
            </div>
            <div class="nav-actions">
                <button class="icon-button" type="button" data-theme-toggle aria-label="تفعيل الوضع الداكن" title="تفعيل الوضع الداكن">
                    <svg class="theme-icon theme-icon--sun" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="12" r="4"/><path d="M12 2v2m0 16v2M4.93 4.93l1.41 1.41m11.32 11.32 1.41 1.41M2 12h2m16 0h2M4.93 19.07l1.41-1.41m11.32-11.32 1.41-1.41"/></svg>
                    <svg class="theme-icon theme-icon--moon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M21 12.8A9 9 0 1 1 11.2 3 7 7 0 0 0 21 12.8Z"/></svg>
                </button>
                <a class="button button-plain" href="{{ $accountDestination }}">{{ $accountActionLabel }}</a>
                <a class="button button-primary" href="{{ $registrationDestination }}">{{ $registrationActionLabel }}</a>
            </div>
            <button class="icon-button menu-button" type="button" data-menu-button aria-label="فتح القائمة" aria-controls="mobile-menu" aria-expanded="false"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M4 7h16M4 12h16M4 17h16"/></svg></button>
        </nav>
        <div class="container mobile-menu" id="mobile-menu" data-mobile-menu>
            <a class="nav-link" href="#main-content">الرئيسية</a><a class="nav-link" href="#about">عن سند</a><a class="nav-link" href="#features">المميزات</a>
            <button class="button button-plain" type="button" data-theme-toggle>تغيير المظهر</button>
            <a class="button button-plain" href="{{ $accountDestination }}">{{ $accountActionLabel }}</a><a class="button button-primary" href="{{ $registrationDestination }}">{{ $registrationActionLabel }}</a>
        </div>
    </header>
    <main id="main-content">
        <section class="hero">
            <div class="container hero-grid">
                <div><span class="eyebrow">رعاية منزلية أكثر قربًا</span><h1>صحتك وصحة عائلتك تستحق متابعة أفضل.</h1><p class="hero-copy">منصة سند تساعدك على متابعة المؤشرات الصحية والأدوية وتنظيم الرعاية الأسرية من مكان واحد.</p><div class="hero-actions"><a class="button button-primary" href="{{ $registrationDestination }}">{{ $isAuthenticated ? 'لوحة التحكم' : 'ابدأ الآن' }} <span aria-hidden="true">←</span></a><a class="button button-secondary" href="#features">اكتشف المميزات</a></div></div>
                <div class="hero-visual"><svg class="hero-image" viewBox="0 0 560 460" role="img" aria-label="رسم لعائلة تقدم الرعاية في المنزل"><rect width="560" height="460" rx="36" fill="#E6F5F2"/><path d="M52 328c65-88 113-42 173-104 45-47 113-20 146 28 25 35 77 35 137-5v177H52Z" fill="#C2EAE3"/><rect x="346" y="84" width="119" height="130" rx="14" fill="#fff"/><path d="M374 109h63v81h-63z" fill="#B9E5DE"/><path d="M402 109v81M374 150h63" stroke="#fff" stroke-width="7"/><path d="M82 239h130v112H82z" fill="#fff"/><path d="M147 239v112" stroke="#B9E5DE" stroke-width="10"/><path d="M83 293h129" stroke="#B9E5DE" stroke-width="10"/><path d="M252 348c0-63 30-119 79-119s79 56 79 119" fill="#0F766E"/><circle cx="331" cy="181" r="49" fill="#E8B999"/><path d="M286 177c4-47 72-67 91-3-28-18-57-9-91 3Z" fill="#123047"/><path d="M175 368c0-53 25-97 68-97s68 44 68 97" fill="#123047"/><circle cx="243" cy="235" r="39" fill="#E8B999"/><path d="M207 231c1-45 65-53 74-2-21-14-50-9-74 2Z" fill="#9A624B"/><path d="M284 297c20 18 50 18 70 1" stroke="#fff" stroke-width="11" stroke-linecap="round"/><path d="M198 303c11 13 29 15 42 4" stroke="#fff" stroke-width="8" stroke-linecap="round"/><circle cx="435" cy="315" r="54" fill="#fff"/><path d="M435 281v68M401 315h68" stroke="#0D9488" stroke-width="14" stroke-linecap="round"/></svg></div>
            </div>
        </section>
        <section class="section section--soft" id="features"><div class="container"><div class="section-heading"><span class="eyebrow">كل ما تحتاجه للرعاية</span><h2>تنظيم أبسط لمتابعة العائلة</h2><p>أدوات واضحة تساعد على إبقاء تفاصيل الرعاية اليومية في مكان واحد.</p></div><div class="feature-grid">
            <article class="card"><div class="feature-art"><svg viewBox="0 0 100 100" fill="none" aria-hidden="true"><rect x="22" y="14" width="56" height="72" rx="8" fill="#fff" stroke="#0D9488" stroke-width="5"/><path d="M34 40h32M34 55h20M34 70h24" stroke="#0D9488" stroke-width="5" stroke-linecap="round"/><path d="m60 56 6 6 12-15" stroke="#16A34A" stroke-width="5" stroke-linecap="round" stroke-linejoin="round"/></svg></div><h3>متابعة المؤشرات الصحية</h3><p>ساعد نفسك وأسرتك على تسجيل ومتابعة القراءات الصحية وتنظيم سجل المتابعة.</p></article>
            <article class="card"><div class="feature-art"><svg viewBox="0 0 100 100" fill="none" aria-hidden="true"><rect x="25" y="31" width="50" height="40" rx="18" fill="#fff" stroke="#0D9488" stroke-width="5"/><path d="M50 31v40" stroke="#0D9488" stroke-width="5"/><path d="M38 22h24v12H38z" fill="#0D9488"/></svg></div><h3>إدارة الأدوية</h3><p>نظّم الأدوية ومواعيد الجرعات بطريقة واضحة تساعد على متابعة الالتزام.</p></article>
            <article class="card"><div class="feature-art"><svg viewBox="0 0 100 100" fill="none" aria-hidden="true"><circle cx="50" cy="32" r="14" fill="#fff" stroke="#0D9488" stroke-width="5"/><circle cx="27" cy="48" r="11" fill="#fff" stroke="#0D9488" stroke-width="5"/><circle cx="73" cy="48" r="11" fill="#fff" stroke="#0D9488" stroke-width="5"/><path d="M50 48c-18 0-28 12-28 31h56c0-19-10-31-28-31Z" fill="#0D9488"/></svg></div><h3>الرعاية الأسرية</h3><p>اربط المريض بأفراد الأسرة ومقدمي الرعاية المصرح لهم ضمن شبكة رعاية منظمة.</p></article>
            <article class="card"><div class="feature-art"><svg viewBox="0 0 100 100" fill="none" aria-hidden="true"><path d="M26 68h48l-6-8V42c0-11-7-18-18-18s-18 7-18 18v18l-6 8Z" fill="#fff" stroke="#0D9488" stroke-width="5" stroke-linejoin="round"/><path d="M43 77c4 6 10 6 14 0" stroke="#0D9488" stroke-width="5" stroke-linecap="round"/><circle cx="72" cy="25" r="9" fill="#D97706"/></svg></div><h3>التنبيهات والتذكيرات</h3><p>تابع التذكيرات والتنبيهات المرتبطة بمواعيد الرعاية والأدوية.</p></article>
        </div></div></section>
        <section class="section" id="about"><div class="container"><div class="section-heading"><span class="eyebrow">كيف يعمل سند</span><h2>خطوات واضحة لبداية منظمة</h2><p>ابدأ من الأساسيات ثم حافظ على متابعة الرعاية ضمن العائلة.</p></div><div class="steps"><article class="step"><span class="step-number">١</span><h3>أنشئ حسابك وأضف ملف المريض.</h3><p>ابدأ ببيانات الرعاية التي تخصك أو تخص أحد أفراد أسرتك.</p></article><article class="step"><span class="step-number">٢</span><h3>نظّم بياناتك الصحية وأدويتك.</h3><p>رتّب المعلومات التي تحتاجها في متابعة الرعاية اليومية.</p></article><article class="step"><span class="step-number">٣</span><h3>تابع الرعاية مع أفراد الأسرة المصرح لهم.</h3><p>شارك المتابعة مع الأشخاص المعنيين ضمن شبكة رعاية منظمة.</p></article></div></div></section>
        <section class="section section--soft"><div class="container"><div class="section-heading"><span class="eyebrow">لماذا سند كير</span><h2>لأن الرعاية اليومية تحتاج إلى وضوح وتنسيق</h2><p>سند كير يجمع عناصر المتابعة والتنظيم الأسري في تجربة هادئة وسهلة الفهم.</p></div><div class="value-grid"><article class="value"><h3>متابعة منظمة</h3><p>احتفظ بمسار الرعاية اليومي واضحًا وسهل الرجوع إليه.</p></article><article class="value"><h3>رعاية تتمحور حول العائلة</h3><p>يساعد على تنسيق الأدوار بين أفراد الأسرة ومقدمي الرعاية المصرح لهم.</p></article><article class="value"><h3>معلومات في مكان واحد</h3><p>رتّب التفاصيل الصحية المرتبطة بالرعاية دون تشتيت.</p></article><article class="value"><h3>تنظيم أفضل للأدوية</h3><p>حافظ على مواعيد الأدوية ضمن خطة متابعة سهلة القراءة.</p></article></div></div></section>
        <section class="section"><div class="container"><div class="cta-panel"><h2>ابدأ رحلة رعاية أكثر تنظيمًا مع سند</h2><p>لأن الاهتمام بصحة العائلة يبدأ بالمتابعة والتنظيم.</p><a class="button" href="{{ $registrationDestination }}">{{ $registrationActionLabel }}</a></div></div></section>
    </main>
    <footer class="site-footer"><div class="container"><div class="footer-grid"><div><a class="brand" href="/" aria-label="SANAD Care، الرئيسية"><svg class="brand-mark" viewBox="0 0 48 48" aria-hidden="true"><rect width="48" height="48" rx="14" fill="#0D9488"/><path fill="#fff" d="M21 17h6v4h4v6h-4v4h-6v-4h-4v-6h4v-4Z"/></svg><span dir="ltr">SANAD Care</span></a><p class="footer-copy">Calm care, coordinated around family.<br>منصة سند كير لتنظيم متابعة الرعاية الصحية المنزلية.</p></div><div class="footer-links"><a href="#main-content">الرئيسية</a><a href="#about">عن سند</a><a href="#features">المميزات</a><a href="{{ $accountDestination }}">{{ $accountActionLabel }}</a><a href="{{ $registrationDestination }}">{{ $registrationActionLabel }}</a></div></div><p class="copyright">© {{ date('Y') }} SANAD Care. جميع الحقوق محفوظة.</p></div></footer>
    <aside class="install-bar" data-install-bar aria-live="polite"><p class="install-copy">ثبّت سند للوصول الأسرع من شاشتك الرئيسية.</p><button class="button button-primary" type="button" data-install-button>تثبيت</button><button class="install-dismiss" type="button" data-install-dismiss aria-label="إغلاق">×</button></aside>
</body>
</html>
