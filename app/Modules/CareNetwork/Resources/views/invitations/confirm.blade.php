<x-layouts.dashboard title="تأكيد دعوة الرعاية" description="راجع بيانات الدعوة والصلاحيات المقترحة قبل إرسالها." breadcrumb="شبكة الرعاية الأسرية">
    <section class="care-network care-network--narrow care-network-invitation-confirm" aria-label="مراجعة دعوة الرعاية">
        @error('invitee_email')
            <div class="care-network-alert care-network-alert--error" role="alert">{{ $message }}</div>
        @enderror

        <article class="care-network-card care-network-confirmation-summary">
            <header class="care-network-card-header">
                <div>
                    <p class="care-network-card-kicker">قبل الإرسال</p>
                    <h2>تفاصيل الدعوة</h2>
                </div>
                <span class="care-network-status care-network-status--pending">بانتظار قبول مقدم الرعاية</span>
            </header>
            <dl class="care-network-details care-network-details--stacked">
                <div>
                    <dt>المريض</dt>
                    <dd>{{ $patient->displayName }}</dd>
                </div>
                <div>
                    <dt>البريد الإلكتروني لمقدم الرعاية</dt>
                    <dd><bdi>{{ session('care_network.invitation_draft.invitee_email') }}</bdi></dd>
                </div>
                <div>
                    <dt>انتهاء الصلاحية</dt>
                    <dd>بعد سبعة أيام من الإرسال</dd>
                </div>
            </dl>
            <p class="care-network-consent-note">إرسال الدعوة لا يفعّل العلاقة. تصبح العلاقة نشطة فقط بعد أن يقبل مقدم الرعاية الدعوة، وتبقى الصلاحيات المختارة مقترحة وغير فعالة حتى ذلك الوقت.</p>
        </article>

        <section class="care-network-card care-network-permissions" aria-labelledby="care-network-confirm-permissions">
            <h2 id="care-network-confirm-permissions">الصلاحيات المقترحة</h2>
            <p class="care-network-section-copy">سيطّلع مقدم الرعاية على هذه الصلاحيات عند مراجعة الدعوة.</p>
            <ul>
                @foreach ($permissionGroups as $group)
                    <li>{{ $permissionLabels[$group] }}</li>
                @endforeach
            </ul>
        </section>

        <div class="care-network-form-actions">
            <form method="POST" action="{{ route('care-network.invitations.store', ['patientProfile' => $patient->patientProfileId]) }}">
                @csrf
                <button class="care-network-primary-button" type="submit">إرسال الدعوة</button>
            </form>
            <a class="care-network-secondary-action" href="{{ route('care-network.invitations.create', ['patientProfile' => $patient->patientProfileId]) }}">تعديل الاختيارات</a>
        </div>
    </section>
</x-layouts.dashboard>
