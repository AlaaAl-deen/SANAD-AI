<x-layouts.dashboard :navigation-context="$navigationContext" title="مساحة المريض" description="متابعة الرعاية والخدمات المتاحة لهذا الملف وفق الصلاحيات المعتمدة." breadcrumb="ملفات المرضى / مساحة المريض">
    <x-slot:actions>
        <a class="button button-secondary" href="{{ route('usermanagement.patients.index') }}">العودة إلى ملفات المرضى</a>
    </x-slot:actions>

    <section class="patient-workspace" aria-labelledby="patient-workspace-heading">
        <header class="patient-workspace-header">
            <p class="patient-workspace-kicker">مساحة المريض</p>
            <h2 id="patient-workspace-heading">{{ $patient->fullName }}</h2>
            <p>رقم المريض: <bdi>{{ $patient->patientNumber }}</bdi></p>
        </header>

        @if ($navigationContext->canViewHealthData || $navigationContext->canViewMedications || $navigationContext->canViewAdherence)
            <section class="patient-workspace-overview" aria-labelledby="patient-workspace-overview-heading">
                <h3 id="patient-workspace-overview-heading">خدمات الرعاية المتاحة</h3>
                <div class="patient-workspace-grid">
                    @if ($navigationContext->canViewHealthData)
                        <a class="patient-workspace-card" href="{{ route('health-data.index', ['patientProfile' => $patientProfileId]) }}">
                            <span class="patient-workspace-card-icon" aria-hidden="true">⌁</span>
                            <span><strong>القراءات الصحية</strong><small>عرض القراءات الصحية المتاحة للملف.</small></span>
                        </a>
                    @endif
                    @if ($navigationContext->canViewMedications)
                        <a class="patient-workspace-card" href="{{ route('medication-management.index', ['patientProfile' => $patientProfileId]) }}">
                            <span class="patient-workspace-card-icon" aria-hidden="true">◈</span>
                            <span><strong>إدارة الأدوية</strong><small>عرض الأدوية والخطط الدوائية المتاحة.</small></span>
                        </a>
                    @endif
                    @if ($navigationContext->canViewAdherence)
                        <a class="patient-workspace-card" href="{{ route('medication-adherence.doses.index', ['patientProfile' => $patientProfileId]) }}">
                            <span class="patient-workspace-card-icon" aria-hidden="true">✓</span>
                            <span><strong>الالتزام الدوائي</strong><small>متابعة الجرعات والإجراءات المتاحة.</small></span>
                        </a>
                    @endif
                </div>
            </section>
        @else
            <section class="patient-workspace-empty" aria-labelledby="patient-workspace-empty-heading">
                <h3 id="patient-workspace-empty-heading">لا توجد خدمات رعاية متاحة حالياً</h3>
                <p>ستظهر الخدمات عندما تكون متاحة لهذا الملف ضمن الصلاحيات المعتمدة.</p>
            </section>
        @endif
    </section>
</x-layouts.dashboard>
