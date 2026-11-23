<x-layouts.dashboard title="طلب الارتباط بمريض" description="أرسل طلب ارتباط باستخدام البريد الإلكتروني للحساب المسؤول عن ملف المريض." breadcrumb="شبكة الرعاية الأسرية">
    <section class="care-network care-network--narrow care-network-request-page" aria-label="طلب ارتباط بمريض">
        <article class="care-network-intro care-network-request-intro">
            <span class="care-network-intro-icon" aria-hidden="true">↔</span>
            <div>
                <h2>ابدأ طلب ارتباط</h2>
                <p>لن تظهر بيانات المريض الصحية، ولن تُفعّل العلاقة قبل موافقة المريض أو ممثله المخوّل.</p>
            </div>
        </article>

        @if (session('status'))
            <div class="care-network-alert care-network-alert--success" role="status">{{ session('status') }}</div>
        @endif
        @if ($errors->any())
            <div class="care-network-alert care-network-alert--error" role="alert">{{ $errors->first() }}</div>
        @endif

        <form method="POST" action="{{ route('care-network.requests.store') }}" class="care-network-form care-network-request-form">
            @csrf
            <div class="care-network-form-heading">
                <p class="care-network-card-kicker">إرسال طلب</p>
                <h2>البريد الإلكتروني للحساب المسؤول عن ملف المريض</h2>
                <p>سيصل الطلب للمراجعة دون كشف أي بيانات صحية أو حالة للحساب.</p>
            </div>
            <div class="care-network-field">
                <label for="care-network-request-patient-email">البريد الإلكتروني للحساب المسؤول عن ملف المريض <span aria-hidden="true">*</span></label>
                <input id="care-network-request-patient-email" name="patient_email" type="email" maxlength="254" required autocomplete="email" value="{{ old('patient_email') }}" @error('patient_email') aria-invalid="true" aria-describedby="care-network-request-patient-email-error" @enderror>
                @error('patient_email')
                    <p class="care-network-field-error" id="care-network-request-patient-email-error">{{ $message }}</p>
                @enderror
            </div>
            <div class="care-network-form-actions">
                <button class="care-network-primary-button" type="submit">إرسال طلب الارتباط</button>
            </div>
        </form>

        <section class="care-network-card care-network-cancellation" aria-labelledby="care-network-cancel-request-heading">
            <div class="care-network-form-heading">
                <p class="care-network-card-kicker">إدارة طلب سابق</p>
                <h2 id="care-network-cancel-request-heading">إلغاء طلب ارتباط معلّق</h2>
                <p>أدخل البريد الإلكتروني نفسه الذي استخدمته عند إرسال الطلب. ستظهر الرسالة نفسها سواء وُجد طلب مطابق أم لا.</p>
            </div>
            <form method="POST" action="{{ route('care-network.requests.cancel') }}" class="care-network-inline-form">
                @csrf
                <div class="care-network-field">
                    <label for="care-network-cancel-patient-email">البريد الإلكتروني للحساب المسؤول عن ملف المريض <span aria-hidden="true">*</span></label>
                    <input id="care-network-cancel-patient-email" name="patient_email" type="email" maxlength="254" required autocomplete="email" @error('patient_email') aria-invalid="true" aria-describedby="care-network-cancel-patient-email-error" @enderror>
                    @error('patient_email')
                        <p class="care-network-field-error" id="care-network-cancel-patient-email-error">{{ $message }}</p>
                    @enderror
                </div>
                <button class="care-network-danger-button" type="submit">إرسال طلب الإلغاء</button>
            </form>
        </section>
    </section>
</x-layouts.dashboard>
