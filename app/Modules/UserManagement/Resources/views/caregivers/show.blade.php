<x-layouts.dashboard title="ملف مقدم الرعاية" description="إدارة ملفك كمقدم رعاية ضمن شبكة SANAD AI." breadcrumb="الملف الشخصي">
    <section dir="rtl" class="account-profile-page caregiver-profile-page" aria-labelledby="caregiver-profile-heading">
        <header class="account-profile-header"><div class="account-profile-avatar" aria-hidden="true">♡</div><div><p class="account-profile-eyebrow">شبكة الرعاية</p><h1 id="caregiver-profile-heading">ملف مقدم الرعاية</h1><p>يساعدك هذا الملف على استخدام أدوات الرعاية المتاحة لك.</p></div></header>
        @if (session('status'))<div class="account-profile-alert is-success" role="status">{{ session('status') }}</div>@endif
        @if ($errors->any())<div class="account-profile-alert is-error" role="alert">{{ $errors->first() }}</div>@endif
        @if ($caregiverProfile)
            <section class="account-profile-card caregiver-profile-card"><div class="caregiver-profile-icon" aria-hidden="true">✓</div><p class="account-profile-eyebrow">الحالة</p><h2>ملف مقدم الرعاية جاهز</h2><p class="account-profile-help">تم إنشاء الملف في {{ $caregiverProfile->created_at?->toDateString() }}.</p><div class="caregiver-profile-actions"><a class="account-profile-link" href="{{ route('care-network.invitations.incoming') }}">دعوات الرعاية الواردة</a><a class="account-profile-link" href="{{ route('care-network.requests.create') }}">طلب الارتباط بمريض</a><a class="account-profile-link" href="{{ route('care-network.relationships.index') }}">علاقات الرعاية</a></div></section>
        @elseif ($canCreate)
            <section class="account-profile-card caregiver-profile-card"><div class="caregiver-profile-icon" aria-hidden="true">+</div><h2>أنشئ ملف مقدم الرعاية</h2><p class="account-profile-help">إنشاء هذا الملف لا ينشئ ملفًا لمريض ولا يفعّل علاقة رعاية أو يمنح وصولًا تلقائيًا إلى معلومات المرضى.</p><form method="POST" action="{{ route('usermanagement.caregiver-profile.store') }}">@csrf<button class="account-profile-primary" type="submit">إنشاء ملف مقدم الرعاية</button></form></section>
        @else
            <section class="account-profile-card caregiver-profile-card"><h2>ملف مقدم الرعاية غير متاح</h2><p class="account-profile-help">يتاح هذا الملف للحسابات التي اختارت دور مقدم الرعاية أثناء استكمال الملف الأولي.</p></section>
        @endif
    </section>
</x-layouts.dashboard>
