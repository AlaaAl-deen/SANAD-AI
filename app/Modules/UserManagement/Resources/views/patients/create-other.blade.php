<x-layouts.dashboard title="إنشاء ملف مريض لشخص آخر" description="أدخل المعلومات الأساسية لإنشاء ملف مريض جديد وفق متطلبات النظام." breadcrumb="ملفات المرضى / إنشاء ملف لشخص آخر">
    <section class="patient-create-other" aria-labelledby="patient-create-other-heading">
        @if (session('status'))<div class="patient-create-alert patient-create-alert--success" role="status">{{ session('status') }}</div>@endif
        @if ($errors->any())
            <div class="patient-create-alert patient-create-alert--error" role="alert"><p>يرجى مراجعة البيانات التالية.</p><ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
        @endif
        <div class="patient-create-introduction">
            <span class="patient-create-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><circle cx="12" cy="8" r="3"></circle><path d="M5 20c.8-3.2 3.1-5 7-5s6.2 1.8 7 5"></path><path d="M18.5 5.5v4m-2-2h4"></path></svg></span>
            <div><h2 id="patient-create-other-heading">معلومات المريض</h2><p>أدخل البيانات الأساسية للشخص الذي تريد إنشاء ملف مريض له.</p></div>
        </div>
        <form method="POST" action="{{ route('usermanagement.patients.store-other') }}" class="patient-create-card patient-create-form">
            @csrf
            <fieldset>
                <legend>البيانات الأساسية</legend>
                <p class="patient-create-form-hint"><span aria-hidden="true">*</span> الحقول المطلوبة</p>
                <div class="patient-create-fields">
                    <div class="patient-create-field">
                        <label for="other-patient-full-name">الاسم الكامل <span aria-hidden="true">*</span></label>
                        <input id="other-patient-full-name" name="full_name" type="text" value="{{ old('full_name') }}" maxlength="255" required autocomplete="name" @error('full_name') aria-invalid="true" aria-describedby="other-patient-full-name-error" @enderror>
                        @error('full_name')<p class="patient-create-field-error" id="other-patient-full-name-error">{{ $message }}</p>@enderror
                    </div>
                    <div class="patient-create-field">
                        <label for="other-patient-date-of-birth">تاريخ الميلاد <span aria-hidden="true">*</span></label>
                        <input id="other-patient-date-of-birth" name="date_of_birth" type="date" value="{{ old('date_of_birth') }}" required @error('date_of_birth') aria-invalid="true" aria-describedby="other-patient-date-of-birth-error" @enderror>
                        <p class="patient-create-field-hint">اختر التاريخ كما هو مسجل في الوثائق الرسمية.</p>
                        @error('date_of_birth')<p class="patient-create-field-error" id="other-patient-date-of-birth-error">{{ $message }}</p>@enderror
                    </div>
                    <div class="patient-create-field">
                        <label for="other-patient-gender">الجنس <span aria-hidden="true">*</span></label>
                        <select id="other-patient-gender" name="gender" required @error('gender') aria-invalid="true" aria-describedby="other-patient-gender-error" @enderror><option value="">اختر الجنس</option><option value="male" @selected(old('gender') === 'male')>ذكر</option><option value="female" @selected(old('gender') === 'female')>أنثى</option></select>
                        @error('gender')<p class="patient-create-field-error" id="other-patient-gender-error">{{ $message }}</p>@enderror
                    </div>
                </div>
            </fieldset>
            <aside class="patient-create-representative-note" aria-label="معلومات التمثيل المعتمد"><p>عند إنشاء الملف بنجاح، ستصبح الممثل المعتمد لهذا الملف وفق آلية النظام.</p><p>إنشاء الملف لا ينشئ علاقة مشاركة عبر شبكة الرعاية الأسرية، ولا يمنح بحد ذاته صلاحية الوصول إلى البيانات الصحية.</p></aside>
            <div class="patient-create-actions"><button class="patient-create-primary-button" type="submit">إنشاء ملف المريض</button><a class="patient-create-secondary-link" href="{{ route('usermanagement.patients.index') }}">العودة إلى ملفات المرضى</a></div>
        </form>
    </section>
</x-layouts.dashboard>
