<x-layouts.dashboard title="إنشاء ملفي الصحي" description="أنشئ ملفك الصحي باستخدام المعلومات الشخصية المرتبطة بحسابك." breadcrumb="ملفات المرضى / إنشاء ملفي الصحي">
    <section class="patient-create-self" aria-labelledby="patient-create-self-heading">
        @if (session('status'))
            <div class="patient-create-alert patient-create-alert--success" role="status">{{ session('status') }}</div>
        @endif
        @if ($errors->any())
            <div class="patient-create-alert patient-create-alert--error" role="alert"><p>تعذر إنشاء الملف الصحي.</p><ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
        @endif
        <article class="patient-create-card patient-create-self-card">
            <span class="patient-create-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M12 21s-7-4.4-7-10.2A4.3 4.3 0 0 1 12 7.5a4.3 4.3 0 0 1 7 3.3C19 16.6 12 21 12 21Z"></path><path d="M9 12h6m-3-3v6"></path></svg></span>
            <h2 id="patient-create-self-heading">إنشاء ملفي الصحي</h2>
            <p class="patient-create-lead">سيستخدم النظام المعلومات الشخصية المرتبطة بحسابك لإنشاء ملف المريض الخاص بك.</p>
            <div class="patient-create-note" role="note"><h3>قبل المتابعة</h3><p>يعتمد إنشاء الملف على اكتمال معلومات الحساب واستيفاء متطلبات الأهلية المعتمدة في النظام.</p></div>
            <form method="POST" action="{{ route('usermanagement.patients.store-self') }}" class="patient-create-actions">
                @csrf
                <button class="patient-create-primary-button" type="submit">إنشاء ملفي الصحي</button>
                <a class="patient-create-secondary-link" href="{{ route('usermanagement.patients.index') }}">العودة إلى ملفات المرضى</a>
            </form>
        </article>
    </section>
</x-layouts.dashboard>
