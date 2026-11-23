<x-layouts.dashboard title="دعوة مقدم رعاية" description="اختر الصلاحيات المقترحة لمقدم الرعاية. لا تُفعّل العلاقة أو الصلاحيات إلا بعد قبول الدعوة." breadcrumb="شبكة الرعاية الأسرية">
    <section class="care-network care-network--narrow care-network-invitation-create" aria-label="إرسال دعوة رعاية">
        <article class="care-network-intro care-network-invitation-intro">
            <span class="care-network-intro-icon" aria-hidden="true">✉</span>
            <div>
                <h2>دعوة مقدم رعاية لملف {{ $patient->displayName }}</h2>
                <p>أدخل البريد الإلكتروني للحساب المسجل، ثم حدّد الصلاحيات التي سيُراجعها مقدم الرعاية قبل القبول.</p>
            </div>
        </article>

        @if ($errors->any())
            <div class="care-network-alert care-network-alert--error" role="alert">{{ $errors->first() }}</div>
        @endif

        <form method="POST" action="{{ route('care-network.invitations.preview', ['patientProfile' => $patient->patientProfileId]) }}" class="care-network-form">
            @csrf
            <section class="care-network-form-section" aria-labelledby="care-network-caregiver-email-heading">
                <div class="care-network-form-heading">
                    <p class="care-network-card-kicker">الخطوة الأولى</p>
                    <h2 id="care-network-caregiver-email-heading">بيانات مقدم الرعاية</h2>
                    <p>يجب أن يكون الحساب نشطًا ومؤهلًا كمقدم رعاية.</p>
                </div>
                <div class="care-network-field">
                    <label for="invitee_email">البريد الإلكتروني لحساب مقدم الرعاية المسجل <span aria-hidden="true">*</span></label>
                    <input id="invitee_email" name="invitee_email" type="email" maxlength="254" required value="{{ old('invitee_email') }}" autocomplete="email" @error('invitee_email') aria-invalid="true" aria-describedby="care-network-invitee-email-error" @enderror>
                    @error('invitee_email')
                        <p class="care-network-field-error" id="care-network-invitee-email-error">{{ $message }}</p>
                    @enderror
                </div>
            </section>

            <fieldset class="care-network-permission-selector" @error('permission_groups') aria-describedby="care-network-permission-groups-error" @enderror>
                <legend>الصلاحيات المقترحة <span aria-hidden="true">*</span></legend>
                <p>اختر صلاحية واحدة على الأقل. ستُعرض هذه الصلاحيات على مقدم الرعاية للمراجعة، ولا تصبح فعالة قبل قبول الدعوة.</p>
                <div class="care-network-checkbox-list">
                    @foreach ($permissionLabels as $value => $label)
                        <label>
                            <input type="checkbox" name="permission_groups[]" value="{{ $value }}" @checked(in_array($value, old('permission_groups', []), true))>
                            <span>
                                <strong>{{ $label }}</strong>
                                <small>{{ match ($value) { 'health_data.view' => 'عرض القراءات الصحية فقط.', 'health_data.record' => 'تسجيل القياسات الصحية ضمن الصلاحيات المعتمدة.', 'medications.manage' => 'إدارة الأدوية ضمن الصلاحيات المعتمدة.', 'medication_adherence.manage' => 'إدارة سجلات الالتزام بالأدوية.', default => '' } }}</small>
                            </span>
                        </label>
                    @endforeach
                </div>
                @error('permission_groups')
                    <p class="care-network-field-error" id="care-network-permission-groups-error">{{ $message }}</p>
                @enderror
            </fieldset>

            <p class="care-network-consent-note">إرسال النموذج يفتح صفحة مراجعة فقط. لن تُنشأ العلاقة أو تُمنح أي صلاحية قبل أن يقبل مقدم الرعاية الدعوة.</p>

            <div class="care-network-form-actions">
                <button class="care-network-primary-button" type="submit">مراجعة الدعوة</button>
                <a class="care-network-secondary-action" href="{{ route('care-network.invitations.outgoing', ['patientProfile' => $patient->patientProfileId]) }}">العودة إلى الدعوات</a>
            </div>
        </form>
    </section>
</x-layouts.dashboard>
