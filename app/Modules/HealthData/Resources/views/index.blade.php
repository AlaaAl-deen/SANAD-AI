@php
    $submittedHealthDataForm = old('health_data_form');
    $contextLabels = [
        'fasting' => 'صائم',
        'after_meal' => 'بعد الوجبة',
        'random' => 'عشوائي',
        'unspecified' => 'غير محدد',
    ];
@endphp

<x-layouts.dashboard title="القراءات الصحية" description="عرض وتسجيل القراءات الصحية المرتبطة بهذا الملف." breadcrumb="الملفات الصحية / القراءات الصحية">
    @if (session('status'))
        <p class="health-data-status" role="status">{{ session('status') }}</p>
    @endif

    <div class="health-data-overview-grid">
        <section class="health-data-panel health-data-panel--pressure" aria-labelledby="pressure-title">
            <header class="health-data-panel-header">
                <div class="health-data-panel-heading">
                    <span class="health-data-type-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M3 12h4l2.5-5 4 10 2.5-5H21"/></svg></span>
                    <div><h2 id="pressure-title">ضغط الدم</h2><p>أحدث قراءات ضغط الدم المسجلة لهذا الملف.</p></div>
                </div>
                <a class="health-data-text-link" href="{{ route('health-data.history', [$patientId, 'blood-pressure']) }}">عرض السجل</a>
            </header>

            @if ($canRecord)
                <form class="health-data-form" method="post" action="{{ route('health-data.pressure.store', $patientId) }}" novalidate>
                    @csrf
                    <input type="hidden" name="health_data_form" value="pressure">
                    <fieldset>
                        <legend>تسجيل قراءة ضغط الدم</legend>
                        <div class="health-data-form-grid health-data-form-grid--pressure">
                            <div class="health-data-field"><label for="pressure-systolic">الانقباضي <span aria-hidden="true">*</span></label><div class="health-data-input-unit"><input id="pressure-systolic" name="systolic" type="number" min="1" max="65535" required value="{{ old('systolic') }}" @error('systolic') aria-invalid="true" aria-describedby="pressure-systolic-error" @enderror><span>mmHg</span></div>@error('systolic')<p id="pressure-systolic-error" class="health-data-error">{{ $message }}</p>@enderror</div>
                            <div class="health-data-field"><label for="pressure-diastolic">الانبساطي <span aria-hidden="true">*</span></label><div class="health-data-input-unit"><input id="pressure-diastolic" name="diastolic" type="number" min="1" max="65535" required value="{{ old('diastolic') }}" @error('diastolic') aria-invalid="true" aria-describedby="pressure-diastolic-error" @enderror><span>mmHg</span></div>@error('diastolic')<p id="pressure-diastolic-error" class="health-data-error">{{ $message }}</p>@enderror</div>
                            <div class="health-data-field"><label for="pressure-pulse">النبض <span class="health-data-optional">اختياري</span></label><input id="pressure-pulse" name="pulse" type="number" min="1" max="65535" value="{{ old('pulse') }}" @error('pulse') aria-invalid="true" aria-describedby="pressure-pulse-error" @enderror>@error('pulse')<p id="pressure-pulse-error" class="health-data-error">{{ $message }}</p>@enderror</div>
                            <div class="health-data-field"><label for="pressure-measured-at">وقت القياس مع فرق UTC <span aria-hidden="true">*</span></label><input id="pressure-measured-at" name="measured_at" type="text" inputmode="text" maxlength="25" placeholder="2026-01-15T09:30:00+03:00" required value="{{ old('measured_at') }}" @if ($submittedHealthDataForm === 'pressure' && $errors->has('measured_at')) aria-invalid="true" aria-describedby="pressure-measured-at-error" @endif>@if ($submittedHealthDataForm === 'pressure' && $errors->has('measured_at'))<p id="pressure-measured-at-error" class="health-data-error">{{ $errors->first('measured_at') }}</p>@endif</div>
                            <div class="health-data-field"><label for="pressure-measured-at-timezone">المنطقة الزمنية للقياس <span aria-hidden="true">*</span></label><select id="pressure-measured-at-timezone" name="measured_at_timezone" required @if ($submittedHealthDataForm === 'pressure' && $errors->has('measured_at_timezone')) aria-invalid="true" aria-describedby="pressure-measured-at-timezone-error" @endif><option value="">اختر منطقة القياس</option>@foreach (\DateTimeZone::listIdentifiers(\DateTimeZone::ALL) as $timezone)<option value="{{ $timezone }}" @selected(old('measured_at_timezone') === $timezone)>{{ $timezone }}</option>@endforeach</select><small>اختر المنطقة التي حدث فيها القياس؛ قد تختلف عن منطقة جهازك.</small>@if ($submittedHealthDataForm === 'pressure' && $errors->has('measured_at_timezone'))<p id="pressure-measured-at-timezone-error" class="health-data-error">{{ $errors->first('measured_at_timezone') }}</p>@endif</div>
                            <div class="health-data-field health-data-field--wide"><label for="pressure-notes">ملاحظات <span class="health-data-optional">اختياري</span></label><textarea id="pressure-notes" name="notes" rows="2" @if ($submittedHealthDataForm === 'pressure' && $errors->has('notes')) aria-invalid="true" aria-describedby="pressure-notes-error" @endif>{{ old('notes') }}</textarea>@if ($submittedHealthDataForm === 'pressure' && $errors->has('notes'))<p id="pressure-notes-error" class="health-data-error">{{ $errors->first('notes') }}</p>@endif</div>
                        </div>
                        <button class="health-data-primary-button" type="submit">حفظ قراءة ضغط الدم</button>
                    </fieldset>
                </form>
            @endif

            <div class="health-data-recent" aria-labelledby="pressure-recent-title">
                <h3 id="pressure-recent-title">القراءات الحديثة</h3>
                @forelse ($pressures as $item)
                    <a class="health-data-reading-card" href="{{ route('health-data.show', [$patientId, 'blood-pressure', $item->id]) }}">
                        <span class="health-data-reading-values" aria-label="ضغط الدم"><span><small>الانقباضي</small><bdi>{{ $item->systolic }}</bdi></span><span><small>الانبساطي</small><bdi>{{ $item->diastolic }}</bdi></span><em>mmHg</em></span>
                        <span class="health-data-reading-details"><span><bdi>{{ $item->measured_at }}</bdi></span>@if ($item->pulse !== null)<span>النبض <bdi>{{ $item->pulse }}</bdi></span>@endif</span>
                        <span class="health-data-reading-arrow" aria-hidden="true">‹</span>
                    </a>
                @empty
                    <div class="health-data-empty"><span aria-hidden="true">↗</span><p>{{ $pressures->currentPage() > 1 ? 'لا توجد قراءات ضغط دم متاحة في هذه الصفحة.' : 'لا توجد قراءات ضغط دم مسجلة بعد.' }}</p></div>
                @endforelse
            </div>
            <div class="health-data-pagination">{{ $pressures->links() }}</div>
        </section>

        <section class="health-data-panel health-data-panel--glucose" aria-labelledby="glucose-title">
            <header class="health-data-panel-header">
                <div class="health-data-panel-heading">
                    <span class="health-data-type-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M5 12h14M12 5v14"/><circle cx="12" cy="12" r="8"/></svg></span>
                    <div><h2 id="glucose-title">سكر الدم</h2><p>أحدث قراءات سكر الدم المسجلة لهذا الملف.</p></div>
                </div>
                <a class="health-data-text-link" href="{{ route('health-data.history', [$patientId, 'blood-glucose']) }}">عرض السجل</a>
            </header>

            @if ($canRecord)
                <form class="health-data-form" method="post" action="{{ route('health-data.glucose.store', $patientId) }}" novalidate>
                    @csrf
                    <input type="hidden" name="health_data_form" value="glucose">
                    <fieldset>
                        <legend>تسجيل قراءة سكر الدم</legend>
                        <div class="health-data-form-grid health-data-form-grid--glucose">
                            <div class="health-data-field"><label for="glucose-value">القيمة <span aria-hidden="true">*</span></label><input id="glucose-value" name="value" type="number" min="0.001" step="0.001" required value="{{ old('value') }}" @error('value') aria-invalid="true" aria-describedby="glucose-value-error" @enderror>@error('value')<p id="glucose-value-error" class="health-data-error">{{ $message }}</p>@enderror</div>
                            <div class="health-data-field"><label for="glucose-unit">الوحدة <span aria-hidden="true">*</span></label><select id="glucose-unit" name="unit" required @error('unit') aria-invalid="true" aria-describedby="glucose-unit-error" @enderror><option value="mg/dL" @selected(old('unit') === 'mg/dL')>mg/dL</option><option value="mmol/L" @selected(old('unit') === 'mmol/L')>mmol/L</option></select>@error('unit')<p id="glucose-unit-error" class="health-data-error">{{ $message }}</p>@enderror</div>
                            <div class="health-data-field"><label for="glucose-context">سياق القياس</label><select id="glucose-context" name="context" @error('context') aria-invalid="true" aria-describedby="glucose-context-error" @enderror><option value="unspecified" @selected(old('context', 'unspecified') === 'unspecified')>غير محدد</option><option value="fasting" @selected(old('context') === 'fasting')>صائم</option><option value="after_meal" @selected(old('context') === 'after_meal')>بعد الوجبة</option><option value="random" @selected(old('context') === 'random')>عشوائي</option></select>@error('context')<p id="glucose-context-error" class="health-data-error">{{ $message }}</p>@enderror</div>
                            <div class="health-data-field"><label for="glucose-measured-at">وقت القياس مع فرق UTC <span aria-hidden="true">*</span></label><input id="glucose-measured-at" name="measured_at" type="text" inputmode="text" maxlength="25" placeholder="2026-01-15T09:30:00+03:00" required value="{{ old('measured_at') }}" @if ($submittedHealthDataForm === 'glucose' && $errors->has('measured_at')) aria-invalid="true" aria-describedby="glucose-measured-at-error" @endif>@if ($submittedHealthDataForm === 'glucose' && $errors->has('measured_at'))<p id="glucose-measured-at-error" class="health-data-error">{{ $errors->first('measured_at') }}</p>@endif</div>
                            <div class="health-data-field"><label for="glucose-measured-at-timezone">المنطقة الزمنية للقياس <span aria-hidden="true">*</span></label><select id="glucose-measured-at-timezone" name="measured_at_timezone" required @if ($submittedHealthDataForm === 'glucose' && $errors->has('measured_at_timezone')) aria-invalid="true" aria-describedby="glucose-measured-at-timezone-error" @endif><option value="">اختر منطقة القياس</option>@foreach (\DateTimeZone::listIdentifiers(\DateTimeZone::ALL) as $timezone)<option value="{{ $timezone }}" @selected(old('measured_at_timezone') === $timezone)>{{ $timezone }}</option>@endforeach</select><small>اختر المنطقة التي حدث فيها القياس؛ قد تختلف عن منطقة جهازك.</small>@if ($submittedHealthDataForm === 'glucose' && $errors->has('measured_at_timezone'))<p id="glucose-measured-at-timezone-error" class="health-data-error">{{ $errors->first('measured_at_timezone') }}</p>@endif</div>
                            <div class="health-data-field health-data-field--wide"><label for="glucose-notes">ملاحظات <span class="health-data-optional">اختياري</span></label><textarea id="glucose-notes" name="notes" rows="2" @if ($submittedHealthDataForm === 'glucose' && $errors->has('notes')) aria-invalid="true" aria-describedby="glucose-notes-error" @endif>{{ old('notes') }}</textarea>@if ($submittedHealthDataForm === 'glucose' && $errors->has('notes'))<p id="glucose-notes-error" class="health-data-error">{{ $errors->first('notes') }}</p>@endif</div>
                        </div>
                        <button class="health-data-primary-button" type="submit">حفظ قراءة سكر الدم</button>
                    </fieldset>
                </form>
            @endif

            <div class="health-data-recent" aria-labelledby="glucose-recent-title">
                <h3 id="glucose-recent-title">القراءات الحديثة</h3>
                @forelse ($glucose as $item)
                    <a class="health-data-reading-card health-data-reading-card--glucose" href="{{ route('health-data.show', [$patientId, 'blood-glucose', $item->id]) }}">
                        <span class="health-data-glucose-value"><bdi>{{ $item->value }}</bdi> <small>{{ $item->unit }}</small></span>
                        <span class="health-data-reading-details"><span><bdi>{{ $item->measured_at }}</bdi></span><span>{{ $contextLabels[$item->context] ?? 'غير محدد' }}</span></span>
                        <span class="health-data-reading-arrow" aria-hidden="true">‹</span>
                    </a>
                @empty
                    <div class="health-data-empty"><span aria-hidden="true">+</span><p>{{ $glucose->currentPage() > 1 ? 'لا توجد قراءات سكر دم متاحة في هذه الصفحة.' : 'لا توجد قراءات سكر دم مسجلة بعد.' }}</p></div>
                @endforelse
            </div>
            <div class="health-data-pagination">{{ $glucose->links() }}</div>
        </section>
    </div>
</x-layouts.dashboard>
