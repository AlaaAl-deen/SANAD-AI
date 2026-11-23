@php
    $personalProfile = $profile->personalProfile;
    $genderLabel = match ($personalProfile->gender) {
        'male' => 'ذكر',
        'female' => 'أنثى',
        default => 'غير مسجل',
    };
    $address = is_string($personalProfile->address) && trim($personalProfile->address) !== ''
        ? $personalProfile->address
        : 'غير مسجل';
@endphp

<x-layouts.dashboard title="ملف المريض" description="عرض المعلومات الشخصية وإدارتها ضمن الصلاحيات المعتمدة." breadcrumb="ملفات المرضى / ملف المريض">
    <x-slot:actions>
        <a class="button button-secondary" href="{{ route('usermanagement.patients.index') }}">العودة إلى ملفات المرضى</a>
    </x-slot:actions>

    <section class="patient-profile-details" aria-labelledby="patient-profile-details-heading">
        @if (session('status'))
            <div class="patient-profile-details-alert patient-profile-details-alert--success" role="status">{{ session('status') }}</div>
        @endif
        @if ($errors->any())
            <div class="patient-profile-details-alert patient-profile-details-alert--error" role="alert">
                <p>يرجى مراجعة البيانات التالية.</p>
                <ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
            </div>
        @endif

        <article class="patient-profile-details-identity">
            <span class="patient-profile-details-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><circle cx="12" cy="8" r="3.25"></circle><path d="M5 20c.8-3.25 3.15-5 7-5s6.2 1.75 7 5"></path></svg></span>
            <div>
                <p class="patient-profile-details-kicker">ملف المريض</p>
                <h2 id="patient-profile-details-heading">{{ $personalProfile->full_name ?: 'غير مسجل' }}</h2>
                <dl class="patient-profile-details-identity-meta">
                    <div><dt>رقم المريض</dt><dd><bdi>{{ $profile->patient_number }}</bdi></dd></div>
                    <div><dt>تاريخ إنشاء الملف</dt><dd><bdi>{{ $profile->created_at?->toDateString() ?? 'غير مسجل' }}</bdi></dd></div>
                </dl>
            </div>
        </article>

        <div class="patient-profile-details-grid">
            <article class="patient-profile-details-card">
                <div class="patient-profile-details-card-heading"><div><h2>المعلومات الشخصية</h2><p>البيانات الأساسية المسجلة في ملف المريض.</p></div></div>
                <dl class="patient-profile-details-list">
                    <div><dt>الاسم الكامل</dt><dd>{{ $personalProfile->full_name ?: 'غير مسجل' }}</dd></div>
                    <div><dt>تاريخ الميلاد</dt><dd><bdi>{{ $personalProfile->date_of_birth?->toDateString() ?? 'غير مسجل' }}</bdi></dd></div>
                    <div><dt>الجنس</dt><dd>{{ $genderLabel }}</dd></div>
                    <div class="patient-profile-details-list-wide"><dt>العنوان</dt><dd>{{ $address }}</dd></div>
                </dl>
            </article>
            <article class="patient-profile-details-card">
                <div class="patient-profile-details-card-heading"><div><h2>معلومات التواصل</h2><p>أرقام الهاتف المتاحة في الملف.</p></div></div>
                @if ($personalProfile->phoneNumbers->isNotEmpty())
                    <ul class="patient-profile-details-phones" aria-label="أرقام الهاتف المسجلة">
                        @foreach ($personalProfile->phoneNumbers as $phone)
                            <li><span aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M8.4 4.5 6.7 6.2a2 2 0 0 0-.5 2.1c1.3 4.1 4.5 7.3 8.6 8.6a2 2 0 0 0 2.1-.5l1.7-1.7-3-3-1.3 1.3a10.8 10.8 0 0 1-3.4-3.4l1.3-1.3Z"></path></svg></span><bdi dir="ltr">{{ $phone->phone_number }}</bdi></li>
                        @endforeach
                    </ul>
                @else
                    <p class="patient-profile-details-empty">لا توجد أرقام هاتف مسجلة لهذا الملف.</p>
                @endif
            </article>
        </div>

        <details class="patient-profile-details-editor" @if ($errors->any()) open @endif>
            <summary>تعديل المعلومات الشخصية</summary>
            <form method="POST" action="{{ route('usermanagement.patients.update', ['patientProfile' => $profile->id]) }}" class="patient-profile-details-form">
                @csrf
                @method('PUT')
                <div class="patient-profile-details-fields">
                    <div class="patient-profile-details-field">
                        <label for="patient-details-full-name">الاسم الكامل <span aria-hidden="true">*</span></label>
                        <input id="patient-details-full-name" name="full_name" type="text" value="{{ old('full_name', $personalProfile->full_name) }}" maxlength="255" required autocomplete="name" @error('full_name') aria-invalid="true" aria-describedby="patient-details-full-name-error" @enderror>
                        @error('full_name')<p class="patient-profile-details-field-error" id="patient-details-full-name-error">{{ $message }}</p>@enderror
                    </div>
                    <div class="patient-profile-details-field">
                        <label for="patient-details-date-of-birth">تاريخ الميلاد <span aria-hidden="true">*</span></label>
                        <input id="patient-details-date-of-birth" name="date_of_birth" type="date" value="{{ old('date_of_birth', $personalProfile->date_of_birth?->toDateString()) }}" required @error('date_of_birth') aria-invalid="true" aria-describedby="patient-details-date-of-birth-error" @enderror>
                        @error('date_of_birth')<p class="patient-profile-details-field-error" id="patient-details-date-of-birth-error">{{ $message }}</p>@enderror
                    </div>
                    <div class="patient-profile-details-field">
                        <label for="patient-details-gender">الجنس <span aria-hidden="true">*</span></label>
                        <select id="patient-details-gender" name="gender" required @error('gender') aria-invalid="true" aria-describedby="patient-details-gender-error" @enderror>
                            <option value="male" @selected(old('gender', $personalProfile->gender) === 'male')>ذكر</option>
                            <option value="female" @selected(old('gender', $personalProfile->gender) === 'female')>أنثى</option>
                        </select>
                        @error('gender')<p class="patient-profile-details-field-error" id="patient-details-gender-error">{{ $message }}</p>@enderror
                    </div>
                    <div class="patient-profile-details-field patient-profile-details-field-wide">
                        <label for="patient-details-address">العنوان <span class="patient-profile-details-optional">اختياري</span></label>
                        <textarea id="patient-details-address" name="address" rows="3" @error('address') aria-invalid="true" aria-describedby="patient-details-address-error" @enderror>{{ old('address', $personalProfile->address) }}</textarea>
                        @error('address')<p class="patient-profile-details-field-error" id="patient-details-address-error">{{ $message }}</p>@enderror
                    </div>
                </div>
                <div class="patient-profile-details-form-actions"><button class="patient-profile-details-save" type="submit">حفظ التعديلات</button></div>
            </form>
        </details>

        <section class="patient-profile-details-care" aria-labelledby="patient-profile-details-care-heading">
            <div class="patient-profile-details-care-heading"><div><h2 id="patient-profile-details-care-heading">شبكة الرعاية الأسرية</h2><p>انتقل إلى الأدوات المتاحة لإدارة علاقات الرعاية لهذا الملف.</p></div></div>
            <div class="patient-profile-details-care-actions">
                <a href="{{ route('care-network.invitations.outgoing', ['patientProfile' => $profile->id]) }}"><strong>إدارة دعوات الرعاية</strong><span>عرض الدعوات المتعلقة بهذا المريض.</span></a>
                <a href="{{ route('care-network.requests.incoming') }}"><strong>طلبات الارتباط الواردة</strong><span>مراجعة طلبات الارتباط المتاحة لك.</span></a>
                <a href="{{ route('care-network.relationships.index') }}"><strong>علاقات الرعاية</strong><span>عرض علاقات الرعاية المسجلة.</span></a>
            </div>
        </section>
    </section>
</x-layouts.dashboard>
