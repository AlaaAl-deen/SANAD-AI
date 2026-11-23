<section class="overview-welcome" aria-labelledby="overview-welcome-title">
    <div>
        <span class="overview-kicker">SANAD AI</span>
        <h2 id="overview-welcome-title">مرحبًا بك في سند</h2>
        <p>رعاية أسرتك تبدأ من متابعة منظمة واهتمام مستمر.</p>
    </div>
    <span class="overview-welcome-mark" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"><path d="M12 21s-7-4.2-7-9.5C5 9.5 6.4 8 8.5 8c1.4 0 2.6.8 3.5 1.9C12.9 8.8 14.1 8 15.5 8 17.6 8 19 9.5 19 11.5 19 16.8 12 21 12 21Z"/><path d="M3 14h4l1.5-2.5 2.2 4 1.6-2.5H17"/></svg></span>
</section>

<section class="overview-section" aria-labelledby="care-profiles-title">
    <div class="overview-section-heading"><div><h2 id="care-profiles-title">ملفات الرعاية</h2><p>مساحة مخصصة للوصول إلى الملفات الصحية للأشخاص الذين تتابع رعايتهم.</p></div></div>
    <article class="overview-empty-state">
        <span class="overview-empty-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"><path d="M4 7h7l2 2h9v10H4z"/><path d="M3 7V5h7l2 2"/><path d="M12 11v5m-2.5-2.5h5"/></svg></span>
        <div><h3>لم تتم إضافة ملفات رعاية بعد</h3><p>يمكنك إضافة ملف مريض لتنظيم متابعة الرعاية الصحية عندما تكون هذه الوظيفة متاحة.</p></div>
    </article>
    <p class="overview-role-note">سيدعم هذا القسم رعايتك الصحية الشخصية، وملفات الأشخاص الذين تتابع رعايتهم، أو كليهما عند توفر بيانات الأدوار المصرح بها.</p>
</section>

<section class="overview-section" aria-labelledby="healthcare-tools-title">
    <div class="overview-section-heading"><div><h2 id="healthcare-tools-title">أدوات الرعاية الصحية</h2><p>أقسام مهيأة لتنظيم عناصر المتابعة اليومية.</p></div></div>
    <div class="overview-shortcuts-grid">
        <x-dashboard.overview-shortcut title="القراءات الصحية" description="متابعة وتسجيل المؤشرات الصحية." icon="activity" />
        <x-dashboard.overview-shortcut title="إدارة الأدوية" description="تنظيم الأدوية ومواعيدها." icon="pill" />
        <x-dashboard.overview-shortcut title="الالتزام الدوائي" description="متابعة الجرعات المسجلة ومواعيدها." icon="calendar-check" />
        <x-dashboard.overview-shortcut title="شبكة الرعاية الأسرية" description="تنظيم روابط الرعاية بين المرضى ومقدمي الرعاية." icon="heart-handshake" :href="route('care-network.patients.index')" />
    </div>
</section>

<div class="overview-lower-grid">
    <section class="overview-section overview-section-card" aria-labelledby="quick-access-title">
        <div class="overview-section-heading"><div><h2 id="quick-access-title">الوصول السريع</h2><p>ستتاح الإجراءات التالية عند ربط الوحدات ذات الصلة.</p></div></div>
        <ul class="overview-action-list">
            <li><span>إضافة قراءة صحية</span><span>غير متاح حاليًا</span></li>
            <li><span>إضافة ملف مريض</span><span>غير متاح حاليًا</span></li>
            <li><span>استعراض الأدوية</span><span>غير متاح حاليًا</span></li>
            <li><span>إدارة شبكة الرعاية</span><span>غير متاح حاليًا</span></li>
        </ul>
    </section>
    <section class="overview-section overview-section-card" aria-labelledby="care-followup-title">
        <div class="overview-section-heading"><div><h2 id="care-followup-title">متابعة الرعاية</h2><p>منطقة مهيأة للمواعيد والأنشطة عند توفر بياناتها.</p></div></div>
        <div class="overview-care-empty"><span class="overview-empty-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"><rect x="4" y="5" width="16" height="15" rx="2"/><path d="M8 3v4m8-4v4M4 10h16"/></svg></span><p>ستظهر هنا أنشطة ومواعيد الرعاية عند توفر بياناتها.</p></div>
    </section>
</div>
