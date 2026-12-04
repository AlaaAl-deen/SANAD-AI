<?php

namespace App\Modules\Telegram\Application;

use App\Models\User;
use App\Modules\CareNetwork\Contracts\PatientDataAccessContract;
use App\Modules\CareNetwork\Domain\PermissionGroup;
use App\Modules\Intelligence\Application\AnalyticsConversationReceiver;
use App\Modules\Intelligence\Exceptions\InvalidAnalyticsSelectionException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

final class TelegramAnalyticsService
{
    private const STATE_TTL_MINUTES = 15;

    private const EXPIRED_MARKER_TTL_MINUTES = 1440;

    public function __construct(
        private readonly PatientDataAccessContract $access,
        private readonly AnalyticsConversationReceiver $analytics,
        private readonly TelegramMessageFormatter $formatter,
    ) {}

    /** @return array{text: string, keyboard: ?array}|null */
    public function handleCallback(int $updateId, int $telegramId, string $callback): ?array
    {
        if ($callback === 'analytics') {
            return $this->withAuthorizedContext($telegramId, null, function (User $account, int $patientId) use ($updateId, $telegramId): array {
                $previous = Cache::get($this->stateKey($telegramId));
                if (is_array($previous) && (int) ($previous['last_update_id'] ?? 0) === $updateId
                    && is_array($previous['last_response'] ?? null)) {
                    return $previous['last_response'];
                }
                $response = $this->periodPrompt();
                $this->putState($telegramId, [
                    'user_id' => (int) $account->getAuthIdentifier(),
                    'patient_profile_id' => $patientId,
                    'last_update_id' => $updateId,
                    'last_response' => $response,
                ]);

                return $response;
            });
        }

        if ($callback === 'analytics_cancel') {
            $this->forgetState($telegramId);

            return ['text' => 'تم إلغاء التحليلات. عُد إلى مساحة المريض للمتابعة.', 'keyboard' => $this->formatter->patientWorkspaceKeyboard()];
        }

        if (in_array($callback, ['main_menu', 'menu'], true)) {
            $this->forgetState($telegramId);

            return null;
        }

        if (preg_match('/\Aanalytics_(period|compare):([a-z0-9]{1,8})\z/D', $callback, $matches) === 1) {
            if (! in_array($matches[2], ['7d', '30d', '90d', 'custom'], true)
                || ($matches[1] === 'compare' && $matches[2] === 'custom')) {
                return $this->periodExpiredResponse();
            }
            $state = Cache::get($this->stateKey($telegramId));
            if (! is_array($state)) {
                if (Cache::has($this->expiredMarkerKey($telegramId))) {
                    $this->forgetState($telegramId);

                    return $this->expiredResponse();
                }

                return $this->periodExpiredResponse();
            }

            return $this->withAuthorizedContext($telegramId, $state, function (User $account, int $patientId) use ($updateId, $telegramId, $matches): array {
                $current = Cache::get($this->stateKey($telegramId));
                if (is_array($current) && (int) ($current['last_update_id'] ?? 0) === $updateId
                    && is_array($current['last_response'] ?? null)) {
                    return $current['last_response'];
                }
                $period = $matches[2];
                if ($period === 'custom') {
                    $response = [
                        'text' => 'أرسل تاريخ البداية ثم النهاية بهذا التنسيق: YYYY-MM-DD YYYY-MM-DD. الحد الأقصى للفترة يحدده النظام.',
                        'keyboard' => $this->customDateKeyboard(),
                    ];
                    $state = Cache::get($this->stateKey($telegramId));
                    if (is_array($state) && $this->stateMatchesContext($state, $account, $patientId)) {
                        $state['stage'] = 'custom_dates';
                        $state['last_update_id'] = $updateId;
                        $state['last_response'] = $response;
                        $this->putState($telegramId, $state);
                    }

                    return $response;
                }
                $includeComparison = $matches[1] === 'compare';
                try {
                    $result = $this->analytics->analyze($account, $patientId, [
                        'period' => $period,
                        'timezone' => 'Asia/Aden',
                        'include_comparison' => $includeComparison,
                    ]);
                    $response = ['text' => $this->formatResult($result, $period, $includeComparison), 'keyboard' => $this->afterResultKeyboard()];
                } catch (InvalidAnalyticsSelectionException) {
                    $response = ['text' => 'الفترة المختارة غير صالحة. اختر فترة متاحة وحاول مرة أخرى.', 'keyboard' => $this->periodKeyboard()];
                } catch (AuthorizationException) {
                    $this->forgetState($telegramId);

                    return $this->inaccessiblePatientResponse();
                } catch (Throwable) {
                    $response = ['text' => 'تعذر إعداد التحليلات حالياً. حاول مرة أخرى لاحقاً.', 'keyboard' => $this->periodKeyboard()];
                }

                $state = Cache::get($this->stateKey($telegramId));
                if (is_array($state) && $this->stateMatchesContext($state, $account, $patientId)) {
                    $state['last_update_id'] = $updateId;
                    $state['last_response'] = $response;
                    $this->putState($telegramId, $state);
                }

                return $response;
            });
        }

        if ((Cache::has($this->stateKey($telegramId)) || Cache::has($this->expiredMarkerKey($telegramId)))
            && $this->switchesFeature($callback)) {
            $this->forgetState($telegramId);
        }

        return null;
    }

    /** @return array{text: string, keyboard: ?array}|null */
    public function handleText(int $updateId, int $telegramId, string $text): ?array
    {
        $text = trim($text);
        $state = Cache::get($this->stateKey($telegramId));
        $hasExpiredMarker = Cache::has($this->expiredMarkerKey($telegramId));

        if (preg_match('/\A\/start(?:@[^\s]+)?(?:\s+.*)?\z/u', $text) === 1) {
            $this->forgetState($telegramId);

            return null;
        }
        if (in_array(mb_strtolower($text), ['/menu', 'menu', 'القائمة'], true)) {
            if (is_array($state) || $hasExpiredMarker) {
                $this->forgetState($telegramId);

                return ['text' => 'القائمة الرئيسية:', 'keyboard' => $this->formatter->menu()];
            }

            return null;
        }
        if (in_array(mb_strtolower($text), ['/cancel', 'cancel', 'إلغاء'], true)) {
            if (is_array($state) || $hasExpiredMarker) {
                $this->forgetState($telegramId);

                return ['text' => 'تم إلغاء التحليلات. عُد إلى مساحة المريض للمتابعة.', 'keyboard' => $this->formatter->patientWorkspaceKeyboard()];
            }

            return null;
        }
        if (! is_array($state)) {
            if ($hasExpiredMarker) {
                $this->forgetState($telegramId);

                return $this->expiredResponse();
            }

            return null;
        }

        return $this->withAuthorizedContext($telegramId, $state, function (User $account, int $patientId) use ($updateId, $telegramId, $text, $state): array {
            $current = Cache::get($this->stateKey($telegramId));
            if (is_array($current) && (int) ($current['last_update_id'] ?? 0) === $updateId
                && is_array($current['last_response'] ?? null)) {
                return $current['last_response'];
            }
            if (($state['stage'] ?? null) !== 'custom_dates') {
                return $this->periodPrompt();
            }
            if (preg_match('/\A(\d{4}-\d{2}-\d{2})\s+(\d{4}-\d{2}-\d{2})\z/D', $text, $dates) !== 1) {
                return [
                    'text' => 'صيغة التاريخ غير صحيحة. أرسل تاريخ البداية ثم النهاية بهذا التنسيق: YYYY-MM-DD YYYY-MM-DD.',
                    'keyboard' => $this->customDateKeyboard(),
                ];
            }

            try {
                $result = $this->analytics->analyze($account, $patientId, [
                    'period' => 'custom',
                    'timezone' => 'Asia/Aden',
                    'start_date' => $dates[1],
                    'end_date' => $dates[2],
                    'include_comparison' => false,
                ]);
                $response = [
                    'text' => $this->formatResult($result, 'custom', false, $dates[1].' — '.$dates[2]),
                    'keyboard' => $this->afterResultKeyboard(),
                ];
            } catch (InvalidAnalyticsSelectionException) {
                $response = [
                    'text' => 'التواريخ أو طول الفترة غير صالح. تحقق من التواريخ واختر فترة ضمن الحد المسموح.',
                    'keyboard' => $this->customDateKeyboard(),
                ];
            } catch (AuthorizationException) {
                $this->forgetState($telegramId);

                return $this->inaccessiblePatientResponse();
            } catch (Throwable) {
                $response = ['text' => 'تعذر إعداد التحليلات حالياً. حاول مرة أخرى لاحقاً.', 'keyboard' => $this->customDateKeyboard()];
            }

            $current = Cache::get($this->stateKey($telegramId));
            if (is_array($current) && $this->stateMatchesContext($current, $account, $patientId)) {
                unset($current['stage']);
                $current['last_update_id'] = $updateId;
                $current['last_response'] = $response;
                $this->putState($telegramId, $current);
            }

            return $response;
        });
    }

    public function deliverySucceeded(int $telegramId, int $updateId): void
    {
        $state = Cache::get($this->stateKey($telegramId));
        if (! is_array($state) || (int) ($state['last_update_id'] ?? 0) !== $updateId) {
            return;
        }

        unset($state['last_update_id'], $state['last_response']);
        $this->putState($telegramId, $state);
    }

    /** @return array{text: string, keyboard: ?array} */
    private function withAuthorizedContext(int $telegramId, ?array $expectedState, callable $operation): array
    {
        try {
            $accountRow = DB::table('telegram_accounts')->where('telegram_id', $telegramId)->first();
            $account = $accountRow === null ? null : User::query()->find((int) $accountRow->user_id);
            if ($account === null || $account->status !== 'active') {
                $this->forgetState($telegramId);

                return ['text' => 'يجب ربط حسابك النشط في سند أولاً لاستخدام التحليلات.', 'keyboard' => null];
            }
            if ($accountRow->selected_patient_profile_id === null) {
                $this->forgetState($telegramId);

                return ['text' => 'اختر ملف المريض أولاً لعرض التحليلات.', 'keyboard' => $this->patientKeyboard()];
            }

            $patientId = (int) $accountRow->selected_patient_profile_id;

            return $this->withPrincipal($account, function () use ($telegramId, $account, $patientId, $expectedState, $operation): array {
                if ($expectedState !== null && ! $this->stateMatchesContext($expectedState, $account, $patientId)) {
                    $this->forgetState($telegramId);

                    return $this->inaccessiblePatientResponse();
                }
                if (! DB::table('patient_profiles')->where('id', $patientId)->exists()
                    || ! $this->canViewPatient($account, $patientId)) {
                    DB::table('telegram_accounts')->where('user_id', $account->id)->update([
                        'selected_patient_profile_id' => null,
                        'updated_at' => now(),
                    ]);
                    $this->forgetState($telegramId);

                    return $this->inaccessiblePatientResponse();
                }

                return $operation($account, $patientId);
            });
        } catch (Throwable) {
            $this->forgetState($telegramId);

            return ['text' => 'تعذر استخدام التحليلات حالياً. حاول مرة أخرى لاحقاً.', 'keyboard' => $this->formatter->patientWorkspaceKeyboard()];
        }
    }

    private function canViewPatient(User $account, int $patientId): bool
    {
        return $this->access->allowsPatientSelfAccess($account, $patientId)
            || $this->access->allowsCaregiverPermission($account, $patientId, PermissionGroup::HealthDataView);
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

    /** @param array<string, mixed> $result */
    private function formatResult(array $result, string $period, bool $includeComparison, ?string $customRange = null): string
    {
        $periodName = $period === 'custom'
            ? 'الفترة '.$customRange
            : ['7d' => 'آخر 7 أيام', '30d' => 'آخر 30 يوماً', '90d' => 'آخر 90 يوماً'][$period];
        $metrics = $result['metrics'] ?? [];
        $pressure = $metrics['blood_pressure'] ?? [];
        $glucose = $metrics['blood_glucose'] ?? [];
        $pressureCount = (int) ($pressure['reading_count'] ?? 0);
        $glucoseCount = (int) ($glucose['reading_count'] ?? 0);
        $lines = ['ملخص التحليلات — '.$periodName.($includeComparison ? ' مقارنة بالفترة السابقة' : ''),
            'عدد القراءات: ضغط الدم '.$pressureCount.'، سكر الدم '.$glucoseCount.'.'];

        if ($pressureCount > 0) {
            $lines[] = 'ضغط الدم ('.($pressure['unit'] ?? 'mmHg').'): '
                .'انقباضي '.$this->statisticSummary($pressure['systolic'] ?? []).'؛ '
                .'انبساطي '.$this->statisticSummary($pressure['diastolic'] ?? []).'؛ '
                .'النبض '.$this->statisticSummary($pressure['pulse'] ?? []).'.';
        }
        if ($glucoseCount > 0) {
            $lines[] = 'سكر الدم ('.($glucose['unit'] ?? 'mmol/L').'): المتوسط '
                .$this->value($glucose['mean'] ?? null).', الأدنى '.$this->value($glucose['minimum'] ?? null)
                .'، الأعلى '.$this->value($glucose['maximum'] ?? null).'.';
        }
        if ($pressureCount === 0 && $glucoseCount === 0) {
            $lines[] = 'لا توجد قراءات مسجلة ضمن هذه الفترة.';
        }

        if ($includeComparison) {
            $trendLabels = ['systolic' => 'الانقباضي', 'diastolic' => 'الانبساطي', 'pulse' => 'النبض', 'blood_glucose' => 'سكر الدم'];
            $trendLines = [];
            foreach ($trendLabels as $key => $label) {
                $trend = $result['trends'][$key] ?? null;
                if (is_array($trend) && ($trend['status'] ?? null) === 'complete') {
                    $trendLines[] = $label.': '.$this->direction((string) ($trend['direction'] ?? '')).' ('.$this->value($trend['delta'] ?? null).').';
                }
            }
            if ($trendLines !== []) {
                $lines[] = 'الاتجاهات: '.implode('، ', $trendLines);
            }
        }

        $coverage = $result['data_quality']['day_coverage']['current'] ?? null;
        if (is_array($coverage)) {
            $missing = [];
            foreach (['blood_pressure' => 'ضغط الدم', 'blood_glucose' => 'سكر الدم'] as $key => $label) {
                $days = $coverage[$key]['fully_missing_days'] ?? null;
                if (is_array($days) && $days !== []) {
                    $missing[] = $label.': '.count($days);
                }
            }
            if ($missing !== []) {
                $lines[] = 'أيام بلا قراءات: '.implode('، ', $missing).'.';
            }
        }

        return implode("\n", $lines);
    }

    private function statisticSummary(array $statistic): string
    {
        return 'متوسط '.$this->value($statistic['mean'] ?? null)
            .'، الأدنى '.$this->value($statistic['minimum'] ?? null)
            .'، الأعلى '.$this->value($statistic['maximum'] ?? null);
    }

    private function value(mixed $value): string
    {
        return is_string($value) || is_int($value) || is_float($value) ? (string) $value : 'غير متاح';
    }

    private function direction(string $direction): string
    {
        return match ($direction) {
            'higher' => 'أعلى',
            'lower' => 'أقل',
            'unchanged' => 'دون تغير',
            default => 'غير متاح',
        };
    }

    /** @return array{text: string, keyboard: array} */
    private function periodPrompt(): array
    {
        return [
            'text' => 'اختر فترة ملخص التحليلات. يمكنك طلب مقارنة مع الفترة السابقة أيضاً.',
            'keyboard' => $this->periodKeyboard(),
        ];
    }

    private function periodKeyboard(): array
    {
        return ['inline_keyboard' => [
            [['text' => '📅 7 أيام', 'callback_data' => 'analytics_period:7d'], ['text' => '📅 30 يوماً', 'callback_data' => 'analytics_period:30d']],
            [['text' => '📅 90 يوماً', 'callback_data' => 'analytics_period:90d']],
            [['text' => '🗓️ فترة مخصصة', 'callback_data' => 'analytics_period:custom']],
            [['text' => '📈 مقارنة 7 أيام', 'callback_data' => 'analytics_compare:7d'], ['text' => '📈 مقارنة 30 يوماً', 'callback_data' => 'analytics_compare:30d']],
            [['text' => '📈 مقارنة 90 يوماً', 'callback_data' => 'analytics_compare:90d']],
            [$this->formatter->workspaceBackButton()],
            [$this->formatter->patientChangeButton(), $this->formatter->mainMenuButton()],
            [['text' => '❌ إلغاء', 'callback_data' => 'analytics_cancel']],
        ]];
    }

    private function afterResultKeyboard(): array
    {
        return ['inline_keyboard' => [
            [['text' => '🔄 فترة أخرى', 'callback_data' => 'analytics'], $this->formatter->workspaceBackButton()],
            [$this->formatter->patientChangeButton(), $this->formatter->mainMenuButton()],
            [['text' => '❌ إلغاء', 'callback_data' => 'analytics_cancel']],
        ]];
    }

    private function customDateKeyboard(): array
    {
        return ['inline_keyboard' => [
            [['text' => '❌ إلغاء التحليلات', 'callback_data' => 'analytics_cancel']],
            [$this->formatter->workspaceBackButton()],
            [$this->formatter->patientChangeButton(), $this->formatter->mainMenuButton()],
        ]];
    }

    private function patientKeyboard(): array
    {
        return ['inline_keyboard' => [
            [['text' => '👥 اختيار المريض', 'callback_data' => 'patients']],
            [$this->formatter->workspaceBackButton()],
            [$this->formatter->patientChangeButton(), $this->formatter->mainMenuButton()],
        ]];
    }

    private function inaccessiblePatientResponse(): array
    {
        return ['text' => 'لم يعد بإمكانك الوصول إلى الملف المحدد. اختر ملف مريض متاحاً ثم حاول مجدداً.', 'keyboard' => $this->patientKeyboard()];
    }

    private function expiredResponse(): array
    {
        return ['text' => 'انتهت جلسة التحليلات. اختر التحليلات من مساحة المريض للبدء من جديد.', 'keyboard' => $this->formatter->patientWorkspaceKeyboard()];
    }

    private function periodExpiredResponse(): array
    {
        return ['text' => 'انتهت صلاحية خيار الفترة. اختر التحليلات من مساحة المريض للبدء من جديد.', 'keyboard' => $this->formatter->patientWorkspaceKeyboard()];
    }

    private function switchesFeature(string $callback): bool
    {
        return in_array($callback, [
            'bp', 'glucose', 'assistant', 'patients', 'patient_current', 'patient_change',
            'medications', 'notifications', 'reading_cancel', 'workspace', 'about', 'main_menu', 'menu',
        ], true) || preg_match('/\Apatient_select:[1-9][0-9]{0,18}\z/D', $callback) === 1;
    }

    private function stateMatchesContext(array $state, User $account, int $patientId): bool
    {
        return isset($state['user_id'], $state['patient_profile_id'])
            && (int) $state['user_id'] === (int) $account->getAuthIdentifier()
            && (int) $state['patient_profile_id'] === $patientId;
    }

    private function putState(int $telegramId, array $state): void
    {
        Cache::put($this->stateKey($telegramId), $state, now()->addMinutes(self::STATE_TTL_MINUTES));
        Cache::put($this->expiredMarkerKey($telegramId), true, now()->addMinutes(self::EXPIRED_MARKER_TTL_MINUTES));
    }

    private function forgetState(int $telegramId): void
    {
        Cache::forget($this->stateKey($telegramId));
        Cache::forget($this->expiredMarkerKey($telegramId));
    }

    private function stateKey(int $telegramId): string
    {
        return 'telegram.analytics.'.$telegramId;
    }

    private function expiredMarkerKey(int $telegramId): string
    {
        return $this->stateKey($telegramId).'.expired-marker';
    }
}
