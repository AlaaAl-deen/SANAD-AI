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

        @if ($navigationContext->canViewHealthData)
            <section class="patient-workspace-analytics" aria-labelledby="patient-workspace-analytics-heading" data-analytics-controls data-analytics-endpoint="{{ route('api.v1.intelligence.analytics.report', ['patientProfile' => $patientProfileId]) }}" aria-busy="false">
                <header class="patient-workspace-analytics-heading">
                    <div>
                        <p class="patient-workspace-kicker">ملخص صحي</p>
                        <h3 id="patient-workspace-analytics-heading">التحليلات الصحية</h3>
                        <p>استعرض ملخص قراءاتك الصحية وتعرّف على التغيرات خلال الفترة التي تختارها.</p>
                    </div>
                </header>

                <div class="patient-workspace-analytics-controls">
                    <div class="patient-workspace-analytics-period">
                        <span class="patient-workspace-analytics-label" id="analytics-period-label">الفترة</span>
                        <input type="hidden" name="period" value="7d" data-analytics-period>
                        <div class="patient-workspace-analytics-period-options" role="group" aria-labelledby="analytics-period-label">
                            <button class="patient-workspace-analytics-period-option" type="button" data-analytics-period-option="7d" aria-pressed="true">آخر 7 أيام</button>
                            <button class="patient-workspace-analytics-period-option" type="button" data-analytics-period-option="30d" aria-pressed="false">آخر 30 يوماً</button>
                            <button class="patient-workspace-analytics-period-option" type="button" data-analytics-period-option="90d" aria-pressed="false">آخر 90 يوماً</button>
                            <button class="patient-workspace-analytics-period-option" type="button" data-analytics-period-option="custom" aria-pressed="false" aria-controls="analytics-custom-date-range" aria-expanded="false">فترة مخصصة</button>
                        </div>
                    </div>

                    <fieldset class="patient-workspace-analytics-date-range" id="analytics-custom-date-range" data-analytics-custom-range hidden disabled>
                        <legend>نطاق التاريخ المخصص</legend>
                        <div class="patient-workspace-analytics-date-grid">
                            <div class="patient-workspace-analytics-field">
                                <label for="analytics-start-date">من تاريخ</label>
                                <input id="analytics-start-date" name="start_date" type="date" dir="ltr" data-analytics-start-date aria-describedby="analytics-selection-error">
                            </div>
                            <div class="patient-workspace-analytics-field">
                                <label for="analytics-end-date">إلى تاريخ</label>
                                <input id="analytics-end-date" name="end_date" type="date" dir="ltr" data-analytics-end-date aria-describedby="analytics-selection-error">
                            </div>
                        </div>
                        <p class="patient-workspace-analytics-help">يُحتسب تاريخ البداية والنهاية ضمن الفترة المختارة.</p>
                        <p class="patient-workspace-analytics-selection-error" id="analytics-selection-error" data-analytics-selection-error role="alert" aria-live="polite" hidden></p>
                    </fieldset>

                    <input type="hidden" name="timezone" value="Asia/Aden" data-analytics-timezone-value>

                    <label class="patient-workspace-analytics-comparison">
                        <input type="checkbox" name="include_comparison" value="true">
                        <span>
                            <strong>مقارنة بالفترة السابقة</strong>
                            <small>اعرض التغيرات مقارنة بفترة زمنية مماثلة.</small>
                        </span>
                    </label>

                    <div class="patient-workspace-analytics-actions">
                        <button class="button button-primary" type="button" data-analytics-submit disabled aria-describedby="analytics-request-status">
                            <span data-analytics-button-ready>تحليل القراءات</span>
                            <span data-analytics-button-loading hidden><span class="patient-workspace-analytics-spinner" aria-hidden="true"></span>جارٍ تحليل القراءات…</span>
                        </button>
                    </div>
                    <p class="patient-workspace-analytics-request-status" id="analytics-request-status" data-analytics-request-status role="status" aria-live="polite" hidden></p>
                </div>

                <section class="patient-workspace-analytics-empty" aria-labelledby="analytics-empty-heading" data-analytics-initial-empty>
                    <span class="patient-workspace-analytics-empty-icon" aria-hidden="true">⌁</span>
                    <div>
                        <h4 id="analytics-empty-heading">لم يتم تحليل القراءات بعد</h4>
                        <p>اختر الفترة الزمنية المناسبة، ثم ابدأ التحليل للاطلاع على ملخص قراءاتك الصحية والمؤشرات الإحصائية.</p>
                    </div>
                </section>

                <div class="patient-workspace-analytics-results" data-analytics-results hidden>
                    <div class="patient-workspace-analytics-result-grid">
                        <section class="patient-workspace-analytics-result-section" aria-labelledby="analytics-pressure-heading">
                            <header class="patient-workspace-analytics-metric-heading">
                                <div><h4 id="analytics-pressure-heading">ضغط الدم والنبض</h4><p data-analytics-metric="blood_pressure.reading_count">—</p></div>
                                <span class="patient-workspace-analytics-status" data-analytics-metric="summary.blood_pressure"></span>
                            </header>
                            <div class="patient-workspace-analytics-metric-grid">
                                <article class="patient-workspace-analytics-metric-card">
                                    <h5>الضغط الانقباضي</h5><p>المتوسط</p><strong data-analytics-metric="blood_pressure.systolic.mean">—</strong><span data-analytics-metric="blood_pressure.systolic.unit">—</span>
                                    <dl><div><dt>الأدنى</dt><dd data-analytics-metric="blood_pressure.systolic.minimum">—</dd></div><div><dt>الأعلى</dt><dd data-analytics-metric="blood_pressure.systolic.maximum">—</dd></div></dl>
                                </article>
                                <article class="patient-workspace-analytics-metric-card">
                                    <h5>الضغط الانبساطي</h5><p>المتوسط</p><strong data-analytics-metric="blood_pressure.diastolic.mean">—</strong><span data-analytics-metric="blood_pressure.diastolic.unit">—</span>
                                    <dl><div><dt>الأدنى</dt><dd data-analytics-metric="blood_pressure.diastolic.minimum">—</dd></div><div><dt>الأعلى</dt><dd data-analytics-metric="blood_pressure.diastolic.maximum">—</dd></div></dl>
                                </article>
                                <article class="patient-workspace-analytics-metric-card">
                                    <h5>النبض</h5><p>المتوسط</p><strong data-analytics-metric="blood_pressure.pulse.mean">—</strong>
                                    <dl><div><dt>الأدنى</dt><dd data-analytics-metric="blood_pressure.pulse.minimum">—</dd></div><div><dt>الأعلى</dt><dd data-analytics-metric="blood_pressure.pulse.maximum">—</dd></div></dl>
                                </article>
                            </div>
                        </section>
                        <section class="patient-workspace-analytics-result-section" aria-labelledby="analytics-glucose-heading">
                            <header class="patient-workspace-analytics-metric-heading">
                                <div><h4 id="analytics-glucose-heading">سكر الدم</h4><p data-analytics-metric="blood_glucose.reading_count">—</p></div>
                                <span class="patient-workspace-analytics-status" data-analytics-metric="summary.blood_glucose"></span>
                            </header>
                            <article class="patient-workspace-analytics-metric-card patient-workspace-analytics-glucose-overall">
                                <h5>ملخص القراءات</h5><p>المتوسط</p><strong data-analytics-metric="blood_glucose.mean">—</strong><span data-analytics-metric="blood_glucose.unit">—</span>
                                <dl><div><dt>الأدنى</dt><dd data-analytics-metric="blood_glucose.minimum">—</dd></div><div><dt>الأعلى</dt><dd data-analytics-metric="blood_glucose.maximum">—</dd></div></dl>
                            </article>
                            <h5 class="patient-workspace-analytics-context-heading">القراءات حسب السياق</h5>
                            <div class="patient-workspace-analytics-context-grid">
                                <article class="patient-workspace-analytics-metric-card"><h5>صائم</h5><p data-analytics-metric="blood_glucose.by_context.fasting.reading_count">—</p><strong data-analytics-metric="blood_glucose.by_context.fasting.mean">—</strong><span data-analytics-metric="blood_glucose.unit">—</span><dl><div><dt>الأدنى</dt><dd data-analytics-metric="blood_glucose.by_context.fasting.minimum">—</dd></div><div><dt>الأعلى</dt><dd data-analytics-metric="blood_glucose.by_context.fasting.maximum">—</dd></div></dl></article>
                                <article class="patient-workspace-analytics-metric-card"><h5>بعد الوجبة</h5><p data-analytics-metric="blood_glucose.by_context.after_meal.reading_count">—</p><strong data-analytics-metric="blood_glucose.by_context.after_meal.mean">—</strong><span data-analytics-metric="blood_glucose.unit">—</span><dl><div><dt>الأدنى</dt><dd data-analytics-metric="blood_glucose.by_context.after_meal.minimum">—</dd></div><div><dt>الأعلى</dt><dd data-analytics-metric="blood_glucose.by_context.after_meal.maximum">—</dd></div></dl></article>
                                <article class="patient-workspace-analytics-metric-card"><h5>عشوائي</h5><p data-analytics-metric="blood_glucose.by_context.random.reading_count">—</p><strong data-analytics-metric="blood_glucose.by_context.random.mean">—</strong><span data-analytics-metric="blood_glucose.unit">—</span><dl><div><dt>الأدنى</dt><dd data-analytics-metric="blood_glucose.by_context.random.minimum">—</dd></div><div><dt>الأعلى</dt><dd data-analytics-metric="blood_glucose.by_context.random.maximum">—</dd></div></dl></article>
                                <article class="patient-workspace-analytics-metric-card"><h5>غير محدد</h5><p data-analytics-metric="blood_glucose.by_context.unspecified.reading_count">—</p><strong data-analytics-metric="blood_glucose.by_context.unspecified.mean">—</strong><span data-analytics-metric="blood_glucose.unit">—</span><dl><div><dt>الأدنى</dt><dd data-analytics-metric="blood_glucose.by_context.unspecified.minimum">—</dd></div><div><dt>الأعلى</dt><dd data-analytics-metric="blood_glucose.by_context.unspecified.maximum">—</dd></div></dl></article>
                            </div>
                        </section>
                    </div>

                    <section class="patient-workspace-analytics-result-section" aria-labelledby="analytics-bp-series-heading">
                        <h4 id="analytics-bp-series-heading">القراءات اليومية لضغط الدم</h4>
                        <p>متوسط الضغط الانقباضي والانبساطي بوحدة mmHg.</p>
                        <ul class="patient-workspace-analytics-legend" aria-label="مفتاح الرسم البياني">
                            <li><span class="patient-workspace-analytics-legend-mark patient-workspace-analytics-legend-mark--systolic" aria-hidden="true"></span>الانقباضي</li>
                            <li><span class="patient-workspace-analytics-legend-mark patient-workspace-analytics-legend-mark--diastolic" aria-hidden="true"></span>الانبساطي</li>
                            <li><span class="patient-workspace-analytics-legend-point" aria-hidden="true"></span>دائرة مفتوحة: تغطية جزئية</li>
                        </ul>
                        <svg class="patient-workspace-analytics-chart" data-analytics-chart="blood_pressure" role="img" aria-labelledby="analytics-bp-series-heading analytics-bp-series-description" viewBox="0 0 720 280" hidden></svg>
                        <p id="analytics-bp-series-description" class="patient-workspace-analytics-chart-description" data-analytics-chart-empty="blood_pressure" role="status" hidden></p>
                        <details class="patient-workspace-analytics-chart-table">
                            <summary>عرض بيانات الرسم البياني كجدول</summary>
                            <div class="patient-workspace-analytics-table-scroll"><table><caption>المتوسطات اليومية لضغط الدم</caption><thead><tr><th scope="col">التاريخ</th><th scope="col">عدد القراءات</th><th scope="col">الانقباضي</th><th scope="col">الانبساطي</th><th scope="col">تغطية اليوم</th></tr></thead><tbody data-analytics-chart-table="blood_pressure"></tbody></table></div>
                        </details>
                    </section>

                    <section class="patient-workspace-analytics-result-section" aria-labelledby="analytics-glucose-series-heading">
                        <h4 id="analytics-glucose-series-heading">القراءات اليومية لسكر الدم</h4>
                        <p>متوسط سكر الدم اليومي بوحدة mmol/L.</p>
                        <ul class="patient-workspace-analytics-legend" aria-label="مفتاح الرسم البياني"><li><span class="patient-workspace-analytics-legend-mark patient-workspace-analytics-legend-mark--glucose" aria-hidden="true"></span>متوسط سكر الدم</li><li><span class="patient-workspace-analytics-legend-point" aria-hidden="true"></span>دائرة مفتوحة: تغطية جزئية</li></ul>
                        <svg class="patient-workspace-analytics-chart" data-analytics-chart="blood_glucose" role="img" aria-labelledby="analytics-glucose-series-heading analytics-glucose-series-description" viewBox="0 0 720 280" hidden></svg>
                        <p id="analytics-glucose-series-description" class="patient-workspace-analytics-chart-description" data-analytics-chart-empty="blood_glucose" role="status" hidden></p>
                        <details class="patient-workspace-analytics-chart-table">
                            <summary>عرض بيانات الرسم البياني كجدول</summary>
                            <div class="patient-workspace-analytics-table-scroll"><table><caption>المتوسطات اليومية لسكر الدم</caption><thead><tr><th scope="col">التاريخ</th><th scope="col">عدد القراءات</th><th scope="col">المتوسط (mmol/L)</th><th scope="col">تغطية اليوم</th></tr></thead><tbody data-analytics-chart-table="blood_glucose"></tbody></table></div>
                        </details>
                    </section>

                    <section class="patient-workspace-analytics-result-section" aria-labelledby="analytics-trends-heading">
                        <h4 id="analytics-trends-heading">مقارنة المؤشرات بالفترة السابقة</h4>
                        <div class="patient-workspace-analytics-trend-grid" data-analytics-trends></div>
                    </section>

                    <section class="patient-workspace-analytics-result-section" aria-labelledby="analytics-quality-heading">
                        <h4 id="analytics-quality-heading">جودة البيانات</h4>
                        <div class="patient-workspace-analytics-quality-overview" data-analytics-quality-overview></div>
                        <details class="patient-workspace-analytics-quality-details">
                            <summary>تفاصيل القراءات والتغطية</summary>
                            <div data-analytics-quality-details></div>
                        </details>
                    </section>
                </div>

                <section class="patient-workspace-smart-summary" aria-labelledby="analytics-smart-summary-heading">
                    <header class="patient-workspace-smart-summary-heading">
                        <span class="patient-workspace-smart-summary-icon" aria-hidden="true">✦</span>
                        <div>
                            <h4 id="analytics-smart-summary-heading">الملخص الذكي</h4>
                            <p>ملخص مبسط يساعدك على فهم أبرز المعلومات والتغيرات في قراءاتك الصحية.</p>
                        </div>
                    </header>
                    <p class="patient-workspace-smart-summary-state" data-smart-summary-empty role="status">لا يتوفر ملخص حتى الآن.</p>
                    <p class="patient-workspace-smart-summary-state" data-smart-summary-loading role="status" aria-live="polite" hidden>جارٍ إعداد الملخص الذكي…</p>
                    <p class="patient-workspace-smart-summary-state patient-workspace-smart-summary-state--error" data-smart-summary-error role="alert" hidden>تعذر إعداد الملخص الذكي حالياً. يرجى المحاولة لاحقاً.</p>
                    <div class="patient-workspace-smart-summary-completed" data-smart-summary-completed dir="rtl" aria-live="polite" hidden>
                        <div class="patient-workspace-smart-summary-explanation" data-smart-summary-explanation dir="rtl"></div>
                        <section class="patient-workspace-smart-summary-references" data-smart-summary-references aria-labelledby="analytics-smart-summary-facts-heading" hidden>
                            <h5 id="analytics-smart-summary-facts-heading">حقائق استند إليها الملخص</h5>
                            <ul class="patient-workspace-smart-summary-facts" data-smart-summary-facts></ul>
                        </section>
                    </div>
                </section>
            </section>
        @endif

        @if ($navigationContext->canViewHealthData || $navigationContext->canViewMedications || $navigationContext->canViewAdherence)
            <section
                class="patient-workspace-assistant"
                aria-labelledby="patient-assistant-heading"
                data-assistant-conversation
                data-assistant-endpoint="{{ route('api.v1.intelligence.assistant.conversation', ['patientProfile' => $patientProfileId]) }}"
                data-patient-profile-id="{{ $patientProfileId }}"
                aria-busy="false"
                dir="rtl"
            >
                <header class="patient-workspace-assistant-heading">
                    <span class="patient-workspace-assistant-icon" aria-hidden="true">✦</span>
                    <div>
                        <p class="patient-workspace-assistant-kicker">مساعد سند الذكي</p>
                        <h3 id="patient-assistant-heading">اسأل عن الرعاية الصحية</h3>
                        <p>يمكنك السؤال عن القراءات الصحية أو جدول الدواء أو سجل الجرعات والتذكيرات المتاحة لهذا الملف.</p>
                    </div>
                </header>

                <div class="patient-workspace-assistant-conversation" data-assistant-messages role="log" aria-live="polite" aria-relevant="additions text">
                    <p class="patient-workspace-assistant-empty" data-assistant-empty>اكتب سؤالك لبدء المحادثة. تبقى الرسائل ظاهرة خلال وجودك في هذه الصفحة فقط.</p>
                </div>
                <p class="patient-workspace-assistant-loading" data-assistant-loading role="status" aria-live="polite" hidden>جارٍ إعداد الإجابة…</p>
                <p class="patient-workspace-assistant-error" data-assistant-error role="alert" aria-live="assertive" hidden></p>

                <form class="patient-workspace-assistant-form" data-assistant-form>
                    <label for="patient-assistant-question">سؤالك</label>
                    <textarea
                        id="patient-assistant-question"
                        name="message"
                        rows="3"
                        maxlength="1000"
                        required
                        placeholder="مثال: ما آخر قراءة لضغط الدم؟"
                        data-assistant-input
                    ></textarea>
                    <div class="patient-workspace-assistant-actions">
                        <p>يعتمد المساعد على المعلومات المتاحة والمصرح بها لهذا الملف.</p>
                        <button class="button button-primary" type="submit" data-assistant-submit>إرسال السؤال</button>
                    </div>
                </form>
            </section>
        @endif
    </section>
</x-layouts.dashboard>
