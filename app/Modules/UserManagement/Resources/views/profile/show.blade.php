<x-layouts.dashboard :title="$completionPage ? 'استكمال الملف الشخصي' : 'الملف الشخصي'" :description="$completionPage ? 'أكمل بياناتك الأساسية للمتابعة.' : 'راجع بياناتك الأساسية وطرق التواصل.'" breadcrumb="الملف الشخصي">
    <section dir="rtl" class="account-profile-page" aria-labelledby="personal-profile-heading">
        <header class="account-profile-header"><div class="account-profile-avatar" aria-hidden="true">◎</div><div><p class="account-profile-eyebrow">الحساب الشخصي</p><h1 id="personal-profile-heading">{{ $completionPage ? 'استكمال الملف الشخصي' : 'الملف الشخصي' }}</h1><p>حافظ على بياناتك محدثة لتجربة أكثر سلاسة.</p></div><span class="account-profile-status {{ $profile->profile_completion_status === 'complete' ? 'is-complete' : '' }}">{{ $profile->profile_completion_status === 'complete' ? 'مكتمل' : 'غير مكتمل' }}</span></header>
        @if (session('status'))<div class="account-profile-alert is-success" role="status">{{ session('status') }}</div>@endif
        @if ($errors->any())<div class="account-profile-alert is-error" role="alert">{{ $errors->first() }}</div>@endif
        @php
            $telegramLinkData = session('telegram_link');
            $telegramFlashExpiresAt = null;
            $telegramFlashExpiry = is_array($telegramLinkData) ? ($telegramLinkData['expires_at'] ?? null) : null;
            if ($telegramFlashExpiry instanceof \DateTimeInterface) {
                $telegramFlashExpiresAt = \Carbon\CarbonImmutable::instance($telegramFlashExpiry);
            } elseif (is_string($telegramFlashExpiry)
                && preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}\.[0-9]{6}Z\z/D', $telegramFlashExpiry) === 1) {
                try {
                    $parsedTelegramFlashExpiry = \Carbon\CarbonImmutable::createFromFormat('!Y-m-d\TH:i:s.u\Z', $telegramFlashExpiry, 'UTC');
                    if ($parsedTelegramFlashExpiry !== null
                        && $parsedTelegramFlashExpiry->format('Y-m-d\TH:i:s.u\Z') === $telegramFlashExpiry) {
                        $telegramFlashExpiresAt = $parsedTelegramFlashExpiry;
                    }
                } catch (\Throwable) {
                    // Invalid or non-canonical session values must not reveal credentials.
                }
            }
            $telegramCredentialsVisible = ! $telegramLinked
                && $telegramPendingExpiresAt !== null
                && ! $telegramLinkExpired
                && is_array($telegramLinkData)
                && $telegramFlashExpiresAt?->getTimestamp() === $telegramPendingExpiresAt->getTimestamp();
        @endphp
        <section class="account-profile-card telegram-link-card" aria-labelledby="telegram-status-heading" data-telegram-link-card>
            <div class="account-profile-card-heading telegram-link-heading">
                <div><p>الاتصال بالتطبيقات</p><h2 id="telegram-status-heading">حساب تيليجرام</h2></div>
                @if ($telegramLinked)
                    <span class="telegram-link-state telegram-link-state--linked">مرتبط</span>
                @elseif ($telegramLinkExpired)
                    <span class="telegram-link-state telegram-link-state--expired">انتهت الصلاحية</span>
                @elseif ($telegramPendingExpiresAt !== null)
                    <span class="telegram-link-state telegram-link-state--pending">بانتظار الربط</span>
                @else
                    <span class="telegram-link-state telegram-link-state--unlinked">غير مرتبط</span>
                @endif
            </div>

            @if ($telegramLinked)
                <p class="telegram-link-description">حسابك مرتبط ببوت سند. يمكنك إلغاء الربط من هنا.</p>
                <form method="POST" action="{{ route('telegram.link.destroy') }}">
                    @csrf @method('DELETE')
                    <button class="account-profile-remove" type="submit">إلغاء ربط تيليجرام</button>
                </form>
            @elseif ($telegramLinkExpired)
                <p class="telegram-link-description" role="status">انتهت صلاحية رمز ورابط الربط. أنشئ بيانات جديدة للمتابعة؛ وسيتم إبطال بيانات الربط السابقة.</p>
                <form method="POST" action="{{ route('telegram.link.start') }}">
                    @csrf
                    <button class="account-profile-primary" type="submit">إنشاء بيانات ربط جديدة</button>
                </form>
            @elseif ($telegramPendingExpiresAt !== null)
                <p class="telegram-link-description">أكمل الربط قبل <time dir="ltr" datetime="{{ $telegramPendingExpiresAt->toIso8601String() }}">{{ $telegramPendingExpiresAt->format('Y-m-d H:i T') }}</time>.</p>
                @if ($telegramCredentialsVisible)
                    <div class="telegram-link-credentials">
                        <div><span class="telegram-link-label">رمز التحقق</span><strong dir="ltr" class="telegram-link-otp">{{ $telegramLinkData['otp'] }}</strong></div>
                        @if (! empty($telegramLinkData['deep_link']))
                            <div class="telegram-link-url-group">
                                <label class="telegram-link-label" for="telegram-deep-link">رابط البوت</label>
                                <div class="telegram-link-url-actions">
                                    <input id="telegram-deep-link" data-telegram-link-value type="url" dir="ltr" readonly value="{{ $telegramLinkData['deep_link'] }}" aria-label="رابط بوت تيليجرام">
                                    <button class="account-profile-secondary" data-telegram-link-copy type="button">نسخ الرابط</button>
                                </div>
                                <a class="account-profile-link telegram-link-open" dir="ltr" href="{{ $telegramLinkData['deep_link'] }}">فتح بوت تيليجرام</a>
                                <p class="telegram-link-copy-status" data-telegram-link-copy-status role="status" aria-live="polite"></p>
                            </div>
                        @endif
                    </div>
                    <p class="account-profile-help">تظهر بيانات الربط مرة واحدة فقط. استخدم الرمز أو افتح الرابط قبل وقت الانتهاء أعلاه.</p>
                @else
                    <p class="account-profile-help">لا يمكن عرض الرمز والرابط مرة أخرى. أنشئ بيانات جديدة؛ وسيُبطل ذلك طلب الربط السابق.</p>
                    <form method="POST" action="{{ route('telegram.link.start') }}">
                        @csrf
                        <button class="account-profile-primary" type="submit">إنشاء بيانات ربط جديدة</button>
                    </form>
                @endif
                <form method="POST" action="{{ route('telegram.link.cancel') }}">
                    @csrf
                    <button class="account-profile-remove" type="submit">إلغاء عملية الربط</button>
                </form>
            @else
                <p class="telegram-link-description">اربط حسابك لاستخدام بوت سند. سيظهر رمز ورابط صالحان حتى وقت الانتهاء المحدد عند الإنشاء.</p>
                <form method="POST" action="{{ route('telegram.link.start') }}">
                    @csrf
                    <button class="account-profile-primary" type="submit">إنشاء بيانات الربط</button>
                </form>
            @endif
        </section>
        <form method="POST" action="{{ route('usermanagement.profile.update') }}" class="account-profile-card account-profile-form">
            @csrf @method('PUT')
            <div class="account-profile-card-heading"><div><p>البيانات الأساسية</p><h2>معلوماتك الشخصية</h2></div><span aria-hidden="true">✦</span></div>
            <div class="account-profile-fields">
                <div><label for="full_name">الاسم الكامل</label><input id="full_name" name="full_name" value="{{ old('full_name', $profile->full_name) }}" maxlength="255" autocomplete="name" required></div>
                <div><label for="date_of_birth">تاريخ الميلاد</label><input id="date_of_birth" name="date_of_birth" type="date" value="{{ old('date_of_birth', $profile->date_of_birth?->toDateString()) }}" required></div>
                <div><label for="gender">الجنس</label><select id="gender" name="gender" required><option value="">اختر الجنس</option><option value="male" @selected(old('gender', $profile->gender) === 'male')>ذكر</option><option value="female" @selected(old('gender', $profile->gender) === 'female')>أنثى</option></select></div>
                <div class="account-profile-field-wide"><label for="address">العنوان <span>(اختياري)</span></label><textarea id="address" name="address" rows="3">{{ old('address', $profile->address) }}</textarea></div>
            </div>
            <fieldset class="account-profile-roles" @disabled($profile->profile_completion_status === 'complete')><legend>الأدوار الأولية</legend><p>اختر الأدوار التي تناسب استخدامك للمنصة.</p><label><input type="checkbox" name="roles[]" value="patient" @checked(in_array('patient', $selectedRoles, true))> مريض</label><label><input type="checkbox" name="roles[]" value="caregiver" @checked(in_array('caregiver', $selectedRoles, true))> مقدم رعاية</label>@if ($profile->profile_completion_status === 'complete')<small>لا يمكن تغيير الأدوار بعد اكتمال الملف.</small>@endif</fieldset>
            <button class="account-profile-primary" type="submit">حفظ الملف الشخصي</button>
        </form>
        <section class="account-profile-card account-profile-phones" aria-labelledby="phone-heading"><div class="account-profile-card-heading"><div><p>طرق التواصل</p><h2 id="phone-heading">أرقام الهاتف</h2></div><span aria-hidden="true">☎</span></div><p class="account-profile-help">أضف أرقامك عند الحاجة. لا يُسمح بتكرار الرقم في ملفك.</p>@forelse ($profile->phoneNumbers as $phone)<div class="account-profile-phone-row"><form method="POST" action="{{ route('usermanagement.profile.phones.update', ['phoneNumber' => $phone->id]) }}">@csrf @method('PUT')<label class="sr-only" for="phone-{{ $phone->id }}">رقم الهاتف</label><input id="phone-{{ $phone->id }}" name="phone_number" value="{{ $phone->phone_number }}" maxlength="32" required><button class="account-profile-secondary" type="submit">تحديث</button></form><form method="POST" action="{{ route('usermanagement.profile.phones.destroy', ['phoneNumber' => $phone->id]) }}">@csrf @method('DELETE')<button class="account-profile-remove" type="submit">حذف الرقم</button></form></div>@empty<p class="account-profile-empty">لم تتم إضافة أرقام هاتف بعد.</p>@endforelse<form method="POST" action="{{ route('usermanagement.profile.phones.store') }}" class="account-profile-add-phone">@csrf<label for="new-phone-number">إضافة رقم هاتف</label><div><input id="new-phone-number" name="phone_number" maxlength="32" required><button class="account-profile-primary" type="submit">إضافة</button></div></form></section>
        @if (in_array('caregiver', $selectedRoles, true))<a class="account-profile-link" href="{{ route('usermanagement.caregiver-profile.show') }}">عرض ملف مقدم الرعاية</a>@endif
        <form method="POST" action="{{ route('identity.logout') }}">@csrf<button class="account-profile-secondary" type="submit">تسجيل الخروج</button></form>
    </section>
</x-layouts.dashboard>
