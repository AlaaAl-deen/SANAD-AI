<x-layouts.dashboard title="ملفات المرضى" description="إدارة ملفات المرضى المتاحة لك والوصول إلى تفاصيلها وفق صلاحياتك." breadcrumb="الرئيسية / ملفات المرضى">
    <x-slot:actions>
        <a class="button button-primary" href="{{ route('usermanagement.patients.create-self') }}">إنشاء ملفي الصحي</a>
        <a class="button button-secondary" href="{{ route('usermanagement.patients.create-other') }}">إنشاء ملف لشخص آخر</a>
    </x-slot:actions>

    @php
        $ownedSection = $directory->ownedOrRepresented;
        $caregiverSection = $directory->caregiverLinked;
        $caregiverPage = $caregiverSection->currentPage;
        $clearSearchQuery = ['caregiver_page' => $caregiverPage];

        $ownedPreviousQuery = request()->query();
        $ownedPreviousQuery['page'] = max(1, $ownedSection->currentPage - 1);
        $ownedPreviousQuery['caregiver_page'] = $caregiverPage;
        $ownedNextQuery = request()->query();
        $ownedNextQuery['page'] = $ownedSection->currentPage + 1;
        $ownedNextQuery['caregiver_page'] = $caregiverPage;

        $caregiverPreviousQuery = request()->query();
        $caregiverPreviousQuery['page'] = $ownedSection->currentPage;
        $caregiverPreviousQuery['caregiver_page'] = max(1, $caregiverPage - 1);
        $caregiverNextQuery = request()->query();
        $caregiverNextQuery['page'] = $ownedSection->currentPage;
        $caregiverNextQuery['caregiver_page'] = $caregiverPage + 1;
    @endphp

    <div class="patient-profiles">
        @if (session('status'))
            <div class="patient-profiles-status" role="status">{{ session('status') }}</div>
        @endif
        @if ($errors->any())
            <div class="patient-profiles-error" role="alert">{{ $errors->first() }}</div>
        @endif

        <section class="patient-directory-section" aria-labelledby="owned-patient-profiles-heading">
            <h2 class="patient-directory-section-title" id="owned-patient-profiles-heading">ملفاتي والملفات التي أمثلها</h2>

            <form method="GET" action="{{ route('usermanagement.patients.index') }}" class="patient-profiles-toolbar" role="search">
                <div class="patient-profiles-search">
                    <label for="patient-search">البحث في ملفاتي والملفات التي أمثلها</label>
                    <div class="patient-profiles-search-control">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="6"></circle><path d="m16 16 4 4"></path></svg>
                        <input id="patient-search" name="q" type="search" value="{{ request('q') }}" placeholder="ابحث بالاسم أو رقم المريض" maxlength="100">
                    </div>
                </div>
                <input type="hidden" name="caregiver_page" value="{{ $caregiverPage }}">
                <div class="patient-profiles-toolbar-actions">
                    <button class="patient-profiles-search-button" type="submit">بحث</button>
                    @if (filled(request('q')))
                        <a class="patient-profiles-clear-link" href="{{ route('usermanagement.patients.index', $clearSearchQuery) }}">مسح البحث</a>
                    @endif
                </div>
            </form>

            @if ($ownedSection->entries !== [])
                <div class="patient-profiles-grid">
                    @foreach ($ownedSection->entries as $patient)
                        @php
                            $genderLabel = match ($patient->gender) {
                                'male' => 'ذكر',
                                'female' => 'أنثى',
                                default => is_string($patient->gender) && trim($patient->gender) !== '' ? $patient->gender : 'غير مسجل',
                            };
                        @endphp
                        <article class="patient-profile-card">
                            <div class="patient-profile-card-heading">
                                <span class="patient-profile-avatar" aria-hidden="true"><svg viewBox="0 0 24 24"><circle cx="12" cy="8" r="3.25"></circle><path d="M5 20c.8-3.25 3.15-5 7-5s6.2 1.75 7 5"></path></svg></span>
                                <div><h3>{{ $patient->fullName }}</h3><p>رقم المريض: <bdi>{{ $patient->patientNumber }}</bdi></p></div>
                            </div>
                            <dl class="patient-profile-meta">
                                <div><dt>تاريخ الميلاد</dt><dd><bdi>{{ $patient->dateOfBirth ?? 'غير مسجل' }}</bdi></dd></div>
                                <div><dt>الجنس</dt><dd>{{ $genderLabel }}</dd></div>
                                <div><dt>تاريخ الإضافة</dt><dd><bdi>{{ $patient->createdAt }}</bdi></dd></div>
                            </dl>
                            <a class="patient-profile-card-action" href="{{ route('patient-workspace.show', ['patientProfile' => $patient->patientProfileId]) }}" aria-label="فتح مساحة المريض {{ $patient->fullName }}">فتح مساحة المريض<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M19 12H5"></path><path d="m11 6-6 6 6 6"></path></svg></a>
                        </article>
                    @endforeach
                </div>
            @else
                <div class="patient-profiles-empty" role="status">
                    <span class="patient-profiles-empty-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M4 6.5A2.5 2.5 0 0 1 6.5 4H10l2 2h5.5A2.5 2.5 0 0 1 20 8.5v9a2.5 2.5 0 0 1-2.5 2.5h-11A2.5 2.5 0 0 1 4 17.5Z"></path><path d="M12 10v5m-2.5-2.5h5"></path></svg></span>
                    <div>
                        @if (filled(request('q')))
                            <h3>لم يتم العثور على ملفات مطابقة لبحثك.</h3>
                            <a class="patient-profiles-clear-link" href="{{ route('usermanagement.patients.index', $clearSearchQuery) }}">مسح البحث</a>
                        @else
                            <h3>لا توجد ملفات مرضى حتى الآن</h3>
                            <p>ستظهر هنا ملفات المرضى المتاحة لك عند إضافتها أو ربطها بحسابك.</p>
                        @endif
                    </div>
                </div>
            @endif

            @if ($ownedSection->lastPage > 1)
                <nav class="patient-profiles-pagination" aria-label="صفحات ملفاتي والملفات التي أمثلها">
                    @if ($ownedSection->currentPage > 1)
                        <a class="patient-directory-pagination-link" href="{{ route('usermanagement.patients.index', $ownedPreviousQuery) }}" rel="prev">السابق</a>
                    @else
                        <span class="patient-directory-pagination-link is-disabled" aria-disabled="true">السابق</span>
                    @endif
                    <span class="patient-directory-pagination-current" aria-current="page">الصفحة {{ $ownedSection->currentPage }} من {{ $ownedSection->lastPage }}</span>
                    @if ($ownedSection->currentPage < $ownedSection->lastPage)
                        <a class="patient-directory-pagination-link" href="{{ route('usermanagement.patients.index', $ownedNextQuery) }}" rel="next">التالي</a>
                    @else
                        <span class="patient-directory-pagination-link is-disabled" aria-disabled="true">التالي</span>
                    @endif
                </nav>
            @endif
        </section>

        <section class="patient-directory-section caregiver-directory-section" aria-labelledby="caregiver-patients-heading">
            <div class="patient-directory-section-heading">
                <h2 class="patient-directory-section-title" id="caregiver-patients-heading">المرضى المرتبطون بي كمقدم رعاية</h2>
                <p>ظهور المريض هنا لا يعني إتاحة تفاصيل ملفه أو بياناته الصحية.</p>
            </div>

            @if ($caregiverSection->entries !== [])
                <div class="patient-profiles-grid caregiver-patient-profiles-grid">
                    @foreach ($caregiverSection->entries as $patient)
                        <article class="patient-profile-card caregiver-patient-card">
                            <h3>{{ $patient->fullName }}</h3>
                            <p>رقم المريض: <bdi>{{ $patient->patientNumber }}</bdi></p>
                            <a class="patient-profile-card-action" href="{{ route('patient-workspace.show', ['patientProfile' => $patient->patientProfileId]) }}" aria-label="فتح مساحة المريض {{ $patient->fullName }}">فتح مساحة المريض<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M19 12H5"></path><path d="m11 6-6 6 6 6"></path></svg></a>
                        </article>
                    @endforeach
                </div>
            @else
                <div class="patient-profiles-empty" role="status">
                    <span class="patient-profiles-empty-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><circle cx="9" cy="8" r="3"></circle><path d="M3 20c0-3.5 2.5-6 6-6s6 2.5 6 6M16 5.5a3 3 0 0 1 0 5.5m2 9c0-2.7-1.1-4.7-3-5.6"></path></svg></span>
                    <div>
                        <h3>لا يوجد مرضى مرتبطون بك كمقدم رعاية حالياً</h3>
                        <p>ستظهر هنا هويات المرضى المرتبطين بك من خلال شبكة الرعاية النشطة.</p>
                    </div>
                </div>
            @endif

            @if ($caregiverSection->lastPage > 1)
                <nav class="patient-profiles-pagination" aria-label="صفحات المرضى المرتبطين بي كمقدم رعاية">
                    @if ($caregiverSection->currentPage > 1)
                        <a class="patient-directory-pagination-link" href="{{ route('usermanagement.patients.index', $caregiverPreviousQuery) }}" rel="prev">السابق</a>
                    @else
                        <span class="patient-directory-pagination-link is-disabled" aria-disabled="true">السابق</span>
                    @endif
                    <span class="patient-directory-pagination-current" aria-current="page">الصفحة {{ $caregiverSection->currentPage }} من {{ $caregiverSection->lastPage }}</span>
                    @if ($caregiverSection->currentPage < $caregiverSection->lastPage)
                        <a class="patient-directory-pagination-link" href="{{ route('usermanagement.patients.index', $caregiverNextQuery) }}" rel="next">التالي</a>
                    @else
                        <span class="patient-directory-pagination-link is-disabled" aria-disabled="true">التالي</span>
                    @endif
                </nav>
            @endif
        </section>
    </div>
</x-layouts.dashboard>
