<x-layouts.dashboard title="شبكة الرعاية الأسرية" description="إدارة دعوات وطلبات وعلاقات الرعاية ضمن الصلاحيات المتاحة لك." breadcrumb="الرعاية الأسرية">
    <x-slot:actions>
        <a class="care-network-primary-button" href="#care-network-owned-patients">دعوة مقدم رعاية</a>
        <a class="care-network-secondary-action" href="{{ route('care-network.requests.create') }}">طلب الارتباط بمريض</a>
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

    <div class="care-network care-network-landing">
        <p class="care-network-privacy-note">تفعيل علاقة الرعاية لا يمنح وصولًا غير محدود إلى البيانات الصحية؛ يعتمد الوصول على الصلاحيات المحددة للعلاقة.</p>

        <section class="care-network-landing-nav" aria-label="إدارة شبكة الرعاية">
            <a class="care-network-nav-card" href="{{ route('care-network.invitations.incoming') }}">
                <span aria-hidden="true">✉</span>
                <div>
                    <h2>دعوات الرعاية الواردة</h2>
                    <p>راجع الدعوات والصلاحيات المطلوبة قبل اتخاذ القرار.</p>
                </div>
            </a>
            <a class="care-network-nav-card" href="{{ route('care-network.requests.incoming') }}">
                <span aria-hidden="true">↔</span>
                <div>
                    <h2>طلبات الارتباط الواردة</h2>
                    <p>راجع طلبات مقدمي الرعاية للملفات التي تملكها أو تمثلها.</p>
                </div>
            </a>
            <a class="care-network-nav-card" href="{{ route('care-network.relationships.index') }}">
                <span aria-hidden="true">⌘</span>
                <div>
                    <h2>علاقات الرعاية</h2>
                    <p>اطلع على العلاقات النشطة وسجل العلاقات السابقة.</p>
                </div>
            </a>
        </section>

        <section class="care-network-directory-section" id="care-network-owned-patients" aria-labelledby="care-network-owned-heading">
            <div class="care-network-section-heading">
                <div>
                    <h2 id="care-network-owned-heading">ملفاتي والملفات التي أمثلها</h2>
                    <p>اختر ملفًا لإدارة دعوات مقدمي الرعاية.</p>
                </div>
            </div>
            <form method="GET" action="{{ route('care-network.patients.index') }}" class="care-network-search" role="search">
                <label for="care-network-patient-search">البحث في ملفاتي والملفات التي أمثلها</label>
                <div>
                    <input id="care-network-patient-search" name="q" type="search" value="{{ request('q') }}" maxlength="100" placeholder="ابحث بالاسم أو رقم المريض">
                    <button class="care-network-primary-button" type="submit">بحث</button>
                </div>
                <input type="hidden" name="caregiver_page" value="{{ $caregiverPage }}">
                @if (filled(request('q')))
                    <a class="care-network-back-link" href="{{ route('care-network.patients.index', $clearSearchQuery) }}">مسح البحث</a>
                @endif
            </form>
            @if ($ownedSection->entries !== [])
                <div class="care-network-patient-grid">
                    @foreach ($ownedSection->entries as $patient)
                        <article class="care-network-patient-card">
                            <span class="care-network-avatar" aria-hidden="true">{{ mb_substr($patient->fullName, 0, 1) }}</span>
                            <div class="care-network-patient-card-content">
                                <p class="care-network-card-kicker">ملف مريض</p>
                                <h3>{{ $patient->fullName }}</h3>
                                <p>رقم المريض: <bdi>{{ $patient->patientNumber }}</bdi></p>
                            </div>
                            <a class="care-network-secondary-action" href="{{ route('care-network.invitations.outgoing', ['patientProfile' => $patient->patientProfileId]) }}">إدارة الدعوات</a>
                        </article>
                    @endforeach
                </div>
            @else
                <div class="care-network-empty" role="status">
                    <span aria-hidden="true">⌘</span>
                    <div>
                        @if (filled(request('q')))
                            <h3>لم يتم العثور على ملفات مطابقة لبحثك.</h3>
                            <a class="care-network-back-link" href="{{ route('care-network.patients.index', $clearSearchQuery) }}">مسح البحث</a>
                        @else
                            <h3>لا توجد ملفات مرضى تملكها أو تمثلها حاليًا.</h3>
                            <p>ستظهر هنا الملفات المتاحة لإدارة دعوات مقدمي الرعاية.</p>
                        @endif
                    </div>
                </div>
            @endif
            @if ($ownedSection->lastPage > 1)
                <nav class="care-network-pagination" aria-label="صفحات ملفاتي والملفات التي أمثلها">
                    @if ($ownedSection->currentPage > 1)
                        <a href="{{ route('care-network.patients.index', $ownedPreviousQuery) }}" rel="prev">السابق</a>
                    @else
                        <span aria-disabled="true">السابق</span>
                    @endif
                    <span aria-current="page">الصفحة {{ $ownedSection->currentPage }} من {{ $ownedSection->lastPage }}</span>
                    @if ($ownedSection->currentPage < $ownedSection->lastPage)
                        <a href="{{ route('care-network.patients.index', $ownedNextQuery) }}" rel="next">التالي</a>
                    @else
                        <span aria-disabled="true">التالي</span>
                    @endif
                </nav>
            @endif
        </section>

        <section class="care-network-directory-section" aria-labelledby="care-network-linked-heading">
            <div class="care-network-section-heading">
                <div>
                    <h2 id="care-network-linked-heading">المرضى المرتبطون بي كمقدم رعاية</h2>
                    <p>ظهور المريض هنا لا يعني إتاحة تفاصيل ملفه أو بياناته الصحية.</p>
                </div>
            </div>
            @if ($caregiverSection->entries !== [])
                <div class="care-network-patient-grid">
                    @foreach ($caregiverSection->entries as $patient)
                        <article class="care-network-patient-card">
                            <span class="care-network-avatar" aria-hidden="true">{{ mb_substr($patient->fullName, 0, 1) }}</span>
                            <div class="care-network-patient-card-content">
                                <p class="care-network-card-kicker">علاقة رعاية نشطة</p>
                                <h3>{{ $patient->fullName }}</h3>
                                <p>رقم المريض: <bdi>{{ $patient->patientNumber }}</bdi></p>
                            </div>
                            <a class="care-network-primary-button" href="{{ route('patient-workspace.show', ['patientProfile' => $patient->patientProfileId]) }}" aria-label="فتح مساحة المريض {{ $patient->fullName }}">فتح مساحة المريض</a>
                        </article>
                    @endforeach
                </div>
            @else
                <div class="care-network-empty" role="status">
                    <span aria-hidden="true">⌘</span>
                    <div>
                        <h3>لا توجد ملفات مرضى مرتبطة بك حاليًا.</h3>
                        <p>ستظهر الملفات هنا بعد تفعيل علاقة رعاية.</p>
                    </div>
                </div>
            @endif
            @if ($caregiverSection->lastPage > 1)
                <nav class="care-network-pagination" aria-label="صفحات المرضى المرتبطين بي كمقدم رعاية">
                    @if ($caregiverSection->currentPage > 1)
                        <a href="{{ route('care-network.patients.index', $caregiverPreviousQuery) }}" rel="prev">السابق</a>
                    @else
                        <span aria-disabled="true">السابق</span>
                    @endif
                    <span aria-current="page">الصفحة {{ $caregiverSection->currentPage }} من {{ $caregiverSection->lastPage }}</span>
                    @if ($caregiverSection->currentPage < $caregiverSection->lastPage)
                        <a href="{{ route('care-network.patients.index', $caregiverNextQuery) }}" rel="next">التالي</a>
                    @else
                        <span aria-disabled="true">التالي</span>
                    @endif
                </nav>
            @endif
        </section>
    </div>
</x-layouts.dashboard>
