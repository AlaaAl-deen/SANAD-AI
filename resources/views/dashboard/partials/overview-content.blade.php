<section class="overview-welcome" aria-labelledby="overview-welcome-title">
    <div>
        <span class="overview-kicker">الرعاية الأسرية</span>
        <h2 id="overview-welcome-title">مرحبًا بك في سند</h2>
        <p>اعثر على ملفات الرعاية المتاحة لك، وانتقل بسهولة إلى خدمات متابعة الأسرة.</p>
    </div>
    <span class="overview-welcome-mark" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"><path d="M12 21s-7-4.2-7-9.5C5 9.5 6.4 8 8.5 8c1.4 0 2.6.8 3.5 1.9C12.9 8.8 14.1 8 15.5 8 17.6 8 19 9.5 19 11.5 19 16.8 12 21 12 21Z"/><path d="M3 14h4l1.5-2.5 2.2 4 1.6-2.5H17"/></svg></span>
</section>

<section class="overview-section" aria-labelledby="family-patients-title">
    <div class="overview-section-heading">
        <div>
            <h2 id="family-patients-title">ملفات المرضى</h2>
            <p>استعرض الملفات المتاحة لحسابك وافتح مساحة المريض وفق صلاحياتك.</p>
        </div>
    </div>
    <div class="overview-shortcuts-grid overview-shortcuts-grid--patients">
        <x-dashboard.overview-shortcut
            title="استعراض ملفات المرضى"
            description="اعثر على ملفاتك والملفات المرتبطة بك، ثم انتقل إلى مساحة المريض."
            icon="folder"
            :href="route('usermanagement.patients.index')"
            :featured="true"
        />
        <x-dashboard.overview-shortcut
            title="إنشاء ملفي الصحي"
            description="افتح نموذج إنشاء ملفك الصحي."
            icon="user-plus"
            :href="route('usermanagement.patients.create-self')"
        />
        <x-dashboard.overview-shortcut
            title="إنشاء ملف لشخص آخر"
            description="افتح نموذج إنشاء ملف لشخص تتابع رعايته."
            icon="users"
            :href="route('usermanagement.patients.create-other')"
        />
    </div>
</section>

<section class="overview-section" aria-labelledby="family-network-title">
    <div class="overview-section-heading">
        <div>
            <h2 id="family-network-title">شبكة الرعاية الأسرية</h2>
            <p>انتقل إلى العلاقات والدعوات والطلبات المتاحة لك.</p>
        </div>
    </div>
    <div class="overview-shortcuts-grid overview-shortcuts-grid--network">
        <x-dashboard.overview-shortcut
            title="علاقات الرعاية"
            description="استعرض علاقات الرعاية المسجلة."
            icon="heart-handshake"
            :href="route('care-network.relationships.index')"
        />
        <x-dashboard.overview-shortcut
            title="دعوات الرعاية الواردة"
            description="راجع الدعوات التي وصلتك."
            icon="mail"
            :href="route('care-network.invitations.incoming')"
        />
        <x-dashboard.overview-shortcut
            title="طلبات الارتباط الواردة"
            description="راجع طلبات الارتباط المتاحة لك."
            icon="inbox"
            :href="route('care-network.requests.incoming')"
        />
    </div>
</section>
