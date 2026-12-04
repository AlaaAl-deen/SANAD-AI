<?php

namespace App\Modules\Telegram\Application;

use App\Models\User;
use App\Modules\HealthData\Application\HealthReadingManager;
use App\Modules\HealthData\Application\HealthReadingValidationRules;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Throwable;

final class TelegramHealthReadingService
{
    private const STATE_TTL_MINUTES = 15;

    private const EXPIRED_MARKER_TTL_MINUTES = 1440;

    public function __construct(
        private readonly HealthReadingManager $readings,
        private readonly TelegramMessageFormatter $formatter,
    ) {}

    /** @return array{text: string, keyboard: ?array}|null */
    public function handleCallback(int $updateId, int $telegramId, string $callback): ?array
    {
        $replay = $this->replayResponse($telegramId, $updateId);
        if ($replay !== null) {
            return $replay;
        }

        if (in_array($callback, ['main_menu', 'menu'], true)) {
            $this->forgetConversation($telegramId);

            return ['text' => 'القائمة الرئيسية:', 'keyboard' => $this->formatter->menu()];
        }

        if (in_array($callback, ['bp', 'glucose'], true)) {
            return $this->begin($updateId, $telegramId, $callback === 'bp' ? 'pressure' : 'glucose');
        }

        if ($callback === 'reading_cancel') {
            $this->forgetConversation($telegramId);

            return ['text' => 'تم إلغاء تسجيل القراءة. عُد إلى مساحة المريض للمتابعة.', 'keyboard' => $this->formatter->patientWorkspaceKeyboard()];
        }

        if (! in_array($callback, ['reading_skip'], true)
            && preg_match('/\Areading_(?:glucose_unit|context):/D', $callback) !== 1) {
            return null;
        }

        return $this->withRecordingAccess($telegramId, function (User $account, int $patientId) use ($updateId, $telegramId, $callback): array {
            $state = Cache::get($this->stateKey($telegramId));
            if (! is_array($state) || ! isset($state['type'], $state['step'])
                || ! in_array($state['type'], ['pressure', 'glucose'], true)) {
                $this->forgetConversation($telegramId);

                return $this->expiredFlow();
            }
            if (! $this->stateMatchesPatient($state, $account, $patientId)) {
                $this->forgetConversation($telegramId);

                return $this->selectionChanged();
            }
            if (($state['status'] ?? null) === 'completed' && is_array($state['last_response'] ?? null)) {
                return $state['last_response'];
            }

            if ($callback === 'reading_skip') {
                if ($state['type'] === 'pressure' && $state['step'] === 'pulse') {
                    $state['data']['pulse'] = null;

                    return $this->savePressure($updateId, $telegramId, $account, $patientId, $state);
                }
                if ($state['type'] === 'glucose' && $state['step'] === 'context') {
                    return $this->saveGlucose($updateId, $telegramId, $account, $patientId, $state, 'unspecified');
                }

                return $this->invalidInput('أدخل القيمة المطلوبة أولاً أو ألغِ التسجيل.');
            }

            if (str_starts_with($callback, 'reading_glucose_unit:')) {
                if ($state['type'] !== 'glucose' || $state['step'] !== 'unit') {
                    return $this->expiredFlow();
                }
                $unit = substr($callback, strlen('reading_glucose_unit:'));
                if (Validator::make(['unit' => $unit], ['unit' => HealthReadingValidationRules::glucoseValues()['unit']])->fails()) {
                    return $this->invalidInput('اختر وحدة قياس صحيحة من الخيارات.');
                }
                $state['data']['unit'] = $unit;
                $state['step'] = 'context';
                return $this->rememberResponse($telegramId, $state, $updateId, $this->contextPrompt());
            }

            if (str_starts_with($callback, 'reading_context:')) {
                if ($state['type'] !== 'glucose' || $state['step'] !== 'context') {
                    return $this->expiredFlow();
                }
                $context = substr($callback, strlen('reading_context:'));
                if (Validator::make(['context' => $context], ['context' => HealthReadingValidationRules::glucoseValues()['context']])->fails()) {
                    return $this->invalidInput('اختر وقت القياس من الخيارات.');
                }

                return $this->saveGlucose($updateId, $telegramId, $account, $patientId, $state, $context);
            }

            return $this->invalidInput('تعذر تنفيذ هذا الخيار. حاول مرة أخرى.');
        });
    }

    /** @return array{text: string, keyboard: ?array}|null */
    public function handleText(int $updateId, int $telegramId, string $text): ?array
    {
        $stateKey = $this->stateKey($telegramId);
        $text = trim($text);
        if (preg_match('/\A\/start(?:@[^\s]+)?(?:\s+.*)?\z/u', $text) === 1) {
            $this->forgetConversation($telegramId);

            return null;
        }
        if (in_array(mb_strtolower($text), ['/menu', 'menu', 'القائمة'], true)) {
            $this->forgetConversation($telegramId);

            return ['text' => 'القائمة الرئيسية:', 'keyboard' => $this->formatter->menu()];
        }

        $state = Cache::get($stateKey);
        if (! is_array($state)) {
            if (Cache::has($this->expiredMarkerKey($telegramId))) {
                $this->forgetConversation($telegramId);

                return $this->expiredFlow();
            }
            if (in_array(mb_strtolower($text), ['/cancel', 'cancel', 'إلغاء'], true)) {
                return ['text' => 'لا توجد عملية نشطة. القائمة الرئيسية:', 'keyboard' => $this->formatter->menu()];
            }

            $userId = DB::table('telegram_accounts')->where('telegram_id', $telegramId)->value('user_id');
            $account = $userId === null ? null : User::query()->find((int) $userId);
            if ($account !== null && $account->status === 'active'
                && preg_match('/\A[0-9]{6}\z/D', $text) !== 1) {
                return ['text' => 'لم أفهم رسالتك. استخدم أزرار القائمة الرئيسية للمتابعة.', 'keyboard' => $this->formatter->menu()];
            }

            return null;
        }
        $replay = $this->replayResponse($telegramId, $updateId);
        if ($replay !== null) {
            return $replay;
        }

        if (in_array(mb_strtolower($text), ['/cancel', 'cancel', 'إلغاء'], true)) {
            $this->forgetConversation($telegramId);

            return ['text' => 'تم إلغاء تسجيل القراءة. عُد إلى مساحة المريض للمتابعة.', 'keyboard' => $this->formatter->patientWorkspaceKeyboard()];
        }

        return $this->withRecordingAccess($telegramId, function (User $account, int $patientId) use ($updateId, $telegramId, $text, $state): array {
            $current = Cache::get($this->stateKey($telegramId));
            if (! is_array($current) || ($current['type'] ?? null) !== ($state['type'] ?? null)
                || ($current['step'] ?? null) !== ($state['step'] ?? null)) {
                return $this->expiredFlow();
            }
            if (! $this->stateMatchesPatient($current, $account, $patientId)) {
                $this->forgetConversation($telegramId);

                return $this->selectionChanged();
            }
            if (($current['status'] ?? null) === 'completed' && is_array($current['last_response'] ?? null)) {
                return $current['last_response'];
            }
            $state = $current;

            if ($state['type'] === 'pressure' && in_array($state['step'], ['systolic', 'diastolic', 'pulse'], true)) {
                $field = $state['step'];
                if (Validator::make([$field => trim($text)], [$field => HealthReadingValidationRules::pressureValues()[$field]])->fails()) {
                    return $this->invalidInput(match ($field) {
                        'systolic' => 'أدخل الضغط الانقباضي كعدد صحيح من 1 إلى 65535.',
                        'diastolic' => 'أدخل الضغط الانبساطي كعدد صحيح من 1 إلى 65535.',
                        default => 'أدخل النبض كعدد صحيح من 1 إلى 65535، أو اختر تخطي.',
                    }, $field === 'pulse' ? $this->pulsePromptKeyboard() : $this->cancelKeyboard());
                }
                $state['data'][$field] = (int) trim($text);
                if ($field === 'systolic') {
                    $state['step'] = 'diastolic';
                    return $this->rememberResponse($telegramId, $state, $updateId, $this->prompt('أدخل ضغط الدم الانبساطي (Diastolic).'));
                }
                if ($field === 'diastolic') {
                    $state['step'] = 'pulse';
                    return $this->rememberResponse($telegramId, $state, $updateId, $this->pulsePrompt());
                }

                return $this->savePressure($updateId, $telegramId, $account, $patientId, $state);
            }

            if ($state['type'] === 'glucose' && $state['step'] === 'value') {
                $value = trim($text);
                if (Validator::make(['value' => $value], ['value' => HealthReadingValidationRules::glucoseValues()['value']])->fails()) {
                    return $this->invalidInput('أدخل قراءة سكر رقمية أكبر من صفر وبحد أقصى ثلاث منازل عشرية.');
                }
                $state['data']['value'] = $value;
                $state['step'] = 'unit';
                return $this->rememberResponse($telegramId, $state, $updateId, $this->unitPrompt());
            }

            return $this->invalidInput('استخدم الأزرار للمتابعة أو أرسل «إلغاء» لإنهاء التسجيل.');
        });
    }

    /** @return array{text: string, keyboard: ?array} */
    private function begin(int $updateId, int $telegramId, string $type): array
    {
        return $this->withRecordingAccess($telegramId, function (User $account, int $patientId) use ($updateId, $telegramId, $type): array {
            $state = [
                'type' => $type,
                'step' => $type === 'pressure' ? 'systolic' : 'value',
                'user_id' => (int) $account->getAuthIdentifier(),
                'patient_profile_id' => $patientId,
                'data' => [],
            ];
            $response = $type === 'pressure'
                ? $this->prompt('أدخل ضغط الدم الانقباضي (Systolic).')
                : $this->prompt('أدخل قراءة السكر.');

            return $this->rememberResponse($telegramId, $state, $updateId, $response);
        });
    }

    public function deliverySucceeded(int $telegramId, int $updateId): void
    {
        $state = Cache::get($this->stateKey($telegramId));
        if (is_array($state) && ($state['status'] ?? null) === 'completed'
            && (int) ($state['last_update_id'] ?? 0) === $updateId) {
            $this->forgetConversation($telegramId);
        }
    }

    /** @return array{text: string, keyboard: ?array} */
    private function withRecordingAccess(int $telegramId, callable $operation): array
    {
        try {
            $userId = DB::table('telegram_accounts')->where('telegram_id', $telegramId)->value('user_id');
            $account = $userId === null ? null : User::query()->find((int) $userId);
            if ($account === null || $account->status !== 'active') {
                $this->forgetConversation($telegramId);

                return ['text' => 'يجب ربط حسابك النشط في سند أولاً لتسجيل القراءات.', 'keyboard' => null];
            }

            return $this->withPrincipal($account, function () use ($account, $telegramId, $operation): array {
                $patientId = DB::table('telegram_accounts')->where('user_id', $account->id)
                    ->value('selected_patient_profile_id');
                if ($patientId === null) {
                    $this->forgetConversation($telegramId);

                    return $this->selectionRequired();
                }
                $patientId = (int) $patientId;
                if (! $this->readings->canAccess($account, $patientId, true)) {
                    $this->forgetConversation($telegramId);
                    if ($this->readings->canAccess($account, $patientId, false)) {
                        return ['text' => 'لا تملك صلاحية تسجيل قراءات لهذا الملف. اختر ملفاً آخر أو تواصل مع مسؤول الرعاية.', 'keyboard' => $this->patientsKeyboard()];
                    }

                    DB::table('telegram_accounts')->where('user_id', $account->id)->update([
                        'selected_patient_profile_id' => null,
                        'updated_at' => now(),
                    ]);

                    return $this->selectionRequired(true);
                }

                return $operation($account, $patientId);
            });
        } catch (Throwable) {
            $this->forgetConversation($telegramId);

            return ['text' => 'تعذر تسجيل القراءة حالياً. حاول مرة أخرى لاحقاً.', 'keyboard' => null];
        }
    }

    private function withPrincipal(User $account, callable $operation): mixed
    {
        $previous = Auth::user();
        Auth::setUser($account);
        try {
            return $operation();
        } finally {
            if ($previous instanceof \Illuminate\Contracts\Auth\Authenticatable) {
                Auth::setUser($previous);
            } else {
                Auth::forgetGuards();
            }
        }
    }

    /** @return array{text: string, keyboard: ?array} */
    private function savePressure(int $updateId, int $telegramId, User $account, int $patientId, array $state): array
    {
        $data = $state['data'] + ['pulse' => null];
        $timestamp = now('Asia/Aden');
        $data['measured_at'] = $timestamp->format('Y-m-d\\TH:i:sP');
        $data['measured_at_timezone'] = 'Asia/Aden';
        Validator::make($data, HealthReadingValidationRules::pressureStore())->validate();
        $reading = $this->readings->recordPressure($account, $patientId, $data);
        $pulse = $reading->pulse === null ? '' : '، النبض '.$reading->pulse;

        $response = ['text' => 'تم تسجيل ضغط الدم بنجاح: '.$reading->systolic.'/'.$reading->diastolic.' mmHg'.$pulse.'.', 'keyboard' => $this->formatter->patientWorkspaceKeyboard()];
        $state['status'] = 'completed';

        return $this->rememberResponse($telegramId, $state, $updateId, $response);
    }

    /** @return array{text: string, keyboard: ?array} */
    private function saveGlucose(int $updateId, int $telegramId, User $account, int $patientId, array $state, string $context): array
    {
        $data = $state['data'] + ['context' => $context];
        $data['context'] = $context;
        $timestamp = now('Asia/Aden');
        $data['measured_at'] = $timestamp->format('Y-m-d\\TH:i:sP');
        $data['measured_at_timezone'] = 'Asia/Aden';
        Validator::make($data, HealthReadingValidationRules::glucoseStore())->validate();
        $reading = $this->readings->recordGlucose($account, $patientId, $data);

        $response = ['text' => 'تم تسجيل قراءة السكر بنجاح: '.$reading->value.' '.$reading->unit.'.', 'keyboard' => $this->formatter->patientWorkspaceKeyboard()];
        $state['status'] = 'completed';

        return $this->rememberResponse($telegramId, $state, $updateId, $response);
    }

    /** @return array{text: string, keyboard: ?array} */
    private function prompt(string $text): array
    {
        return ['text' => $text, 'keyboard' => $this->cancelKeyboard()];
    }

    /** @return array{text: string, keyboard: ?array} */
    private function pulsePrompt(): array
    {
        return ['text' => 'أدخل النبض (Pulse)، أو اختر تخطي.', 'keyboard' => $this->pulsePromptKeyboard()];
    }

    private function pulsePromptKeyboard(): array
    {
        return ['inline_keyboard' => [
            [['text' => '⏭️ تخطي النبض', 'callback_data' => 'reading_skip']],
            [['text' => '❌ إلغاء العملية', 'callback_data' => 'reading_cancel']],
            [$this->formatter->workspaceBackButton()],
            [$this->formatter->patientChangeButton(), $this->formatter->mainMenuButton()],
        ]];
    }

    /** @return array{text: string, keyboard: ?array} */
    private function unitPrompt(): array
    {
        return ['text' => 'اختر وحدة القياس.', 'keyboard' => ['inline_keyboard' => [
            [['text' => 'mg/dL', 'callback_data' => 'reading_glucose_unit:mg/dL'], ['text' => 'mmol/L', 'callback_data' => 'reading_glucose_unit:mmol/L']],
            [['text' => '❌ إلغاء العملية', 'callback_data' => 'reading_cancel']],
            [$this->formatter->workspaceBackButton()],
            [$this->formatter->patientChangeButton(), $this->formatter->mainMenuButton()],
        ]]];
    }

    /** @return array{text: string, keyboard: ?array} */
    private function contextPrompt(): array
    {
        return ['text' => 'اختر وقت القياس.', 'keyboard' => ['inline_keyboard' => [
            [['text' => '⏱️ صائم', 'callback_data' => 'reading_context:fasting'], ['text' => '🍽️ بعد الأكل', 'callback_data' => 'reading_context:after_meal']],
            [['text' => '🎲 عشوائي', 'callback_data' => 'reading_context:random'], ['text' => '➖ غير محدد', 'callback_data' => 'reading_context:unspecified']],
            [['text' => '⏭️ تخطي', 'callback_data' => 'reading_skip'], ['text' => '❌ إلغاء العملية', 'callback_data' => 'reading_cancel']],
            [$this->formatter->workspaceBackButton()],
            [$this->formatter->patientChangeButton(), $this->formatter->mainMenuButton()],
        ]]];
    }

    /** @return array{text: string, keyboard: ?array} */
    private function invalidInput(string $message, ?array $keyboard = null): array
    {
        return ['text' => $message, 'keyboard' => $keyboard ?? $this->cancelKeyboard()];
    }

    /** @return array{text: string, keyboard: ?array} */
    private function expiredFlow(): array
    {
        return ['text' => 'انتهت جلسة تسجيل القراءة. ابدأ التسجيل من مساحة المريض مرة أخرى.', 'keyboard' => $this->formatter->patientWorkspaceKeyboard()];
    }

    /** @return array{text: string, keyboard: ?array} */
    private function selectionChanged(): array
    {
        return ['text' => 'تغير ملف المريض المحدد أثناء التسجيل. اختر الملف المطلوب وابدأ العملية من جديد.', 'keyboard' => ['inline_keyboard' => [[$this->formatter->patientChangeButton()], [$this->formatter->mainMenuButton()]]]];
    }

    private function stateMatchesPatient(array $state, User $account, int $patientId): bool
    {
        return isset($state['user_id'], $state['patient_profile_id'])
            && (int) $state['user_id'] === (int) $account->getAuthIdentifier()
            && (int) $state['patient_profile_id'] === $patientId;
    }

    /** @return array{text: string, keyboard: ?array} */
    private function selectionRequired(bool $inaccessible = false): array
    {
        $text = $inaccessible
            ? 'لم يعد بإمكانك الوصول إلى الملف المحدد. اختر ملف مريض آخر للمتابعة.'
            : 'اختر ملف المريض أولاً قبل تسجيل القراءة.';

        return ['text' => $text, 'keyboard' => $this->patientsKeyboard()];
    }

    private function cancelKeyboard(): array
    {
        return ['inline_keyboard' => [[
            ['text' => '❌ إلغاء العملية', 'callback_data' => 'reading_cancel'],
        ], [
            $this->formatter->workspaceBackButton(),
        ], [
            $this->formatter->patientChangeButton(), $this->formatter->mainMenuButton(),
        ]]];
    }

    private function patientsKeyboard(): array
    {
        return ['inline_keyboard' => [
            [['text' => '👥 اختيار ملف المريض', 'callback_data' => 'patients']],
            [$this->formatter->workspaceBackButton()],
            [$this->formatter->mainMenuButton()],
        ]];
    }

    private function putState(int $telegramId, array $state): void
    {
        Cache::put($this->stateKey($telegramId), $state, now()->addMinutes(self::STATE_TTL_MINUTES));
        Cache::put($this->expiredMarkerKey($telegramId), true, now()->addMinutes(self::EXPIRED_MARKER_TTL_MINUTES));
    }

    private function forgetConversation(int $telegramId): void
    {
        Cache::forget($this->stateKey($telegramId));
        Cache::forget($this->expiredMarkerKey($telegramId));
    }

    private function expiredMarkerKey(int $telegramId): string
    {
        return $this->stateKey($telegramId).'.expired-marker';
    }

    /** @return array{text: string, keyboard: ?array}|null */
    private function replayResponse(int $telegramId, int $updateId): ?array
    {
        $state = Cache::get($this->stateKey($telegramId));
        if (! is_array($state) || (int) ($state['last_update_id'] ?? 0) !== $updateId
            || ! is_array($state['last_response'] ?? null)) {
            return null;
        }

        return $state['last_response'];
    }

    private function rememberResponse(int $telegramId, array $state, int $updateId, array $response): array
    {
        $state['last_update_id'] = $updateId;
        $state['last_response'] = $response;
        $this->putState($telegramId, $state);

        return $response;
    }

    private function stateKey(int $telegramId): string
    {
        return 'telegram.health-reading.'.$telegramId;
    }

    public function clearForNavigation(int $telegramId): void
    {
        $this->forgetConversation($telegramId);
    }
}
