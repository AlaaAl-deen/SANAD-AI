<?php

namespace App\Modules\Telegram\Application;

use App\Models\User;
use App\Modules\CareNetwork\Contracts\PatientDataAccessContract;
use App\Modules\CareNetwork\Domain\PermissionGroup;
use App\Modules\Intelligence\Application\AssistantConversationReceiver;
use App\Modules\Intelligence\Http\Requests\AssistantConversationRequest;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Throwable;

final class TelegramAssistantService
{
    private const STATE_TTL_MINUTES = 15;

    private const EXPIRED_MARKER_TTL_MINUTES = 1440;

    public function __construct(
        private readonly PatientDataAccessContract $access,
        private readonly AssistantConversationReceiver $assistant,
        private readonly TelegramMessageFormatter $formatter,
    ) {}

    /** @return array{text: string, keyboard: ?array}|null */
    public function handleCallback(int $updateId, int $telegramId, string $callback): ?array
    {
        $replay = $this->replayResponse($telegramId, $updateId);
        if ($replay !== null) {
            return $replay;
        }

        if ($callback === 'assistant') {
            return $this->enter($updateId, $telegramId);
        }
        if ($callback === 'assistant_cancel') {
            $this->forgetState($telegramId);

            return ['text' => 'تم إلغاء وضع المساعد الذكي. عُد إلى مساحة المريض للمتابعة.', 'keyboard' => $this->formatter->patientWorkspaceKeyboard()];
        }
        if (in_array($callback, ['main_menu', 'menu'], true)) {
            $this->forgetState($telegramId);

            return null;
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

                return ['text' => 'تم إلغاء وضع المساعد الذكي. عُد إلى مساحة المريض للمتابعة.', 'keyboard' => $this->formatter->patientWorkspaceKeyboard()];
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
            if (! is_array($current) || ! $this->stateMatchesContext($current, $account, $patientId)) {
                $this->forgetState($telegramId);

                return $this->patientChangedResponse();
            }

            if ((int) ($current['last_update_id'] ?? 0) === $updateId
                && is_array($current['last_response'] ?? null)) {
                return $current['last_response'];
            }

            $validator = Validator::make(
                ['message' => $text],
                ['message' => AssistantConversationRequest::messageRules()],
            );
            if ($validator->fails()) {
                return $this->invalidQuestion($text);
            }

            $input = ['message' => $text, 'timezone' => 'Asia/Aden'];
            if (is_string($current['context_token'] ?? null)) {
                $input['context_token'] = $current['context_token'];
            }

            try {
                $result = $this->assistant->receive($account, $patientId, $input);
                $response = $this->formatAssistantResult($result);
                $current['context_token'] = is_string($result['conversation_context'] ?? null)
                    ? $result['conversation_context'] : null;
            } catch (AuthorizationException) {
                $this->forgetState($telegramId);

                return ['text' => 'لا تملك صلاحية عرض بيانات هذا الملف. اختر ملفاً آخر للمتابعة.', 'keyboard' => $this->patientKeyboard()];
            } catch (ValidationException) {
                $response = ['text' => 'لم أتمكن من فهم السؤال. أرسله باللغة العربية وبحد أقصى 1000 حرف.', 'keyboard' => $this->assistantKeyboard()];
            } catch (Throwable) {
                $response = ['text' => 'تعذر الوصول إلى المساعد حالياً. حاول مرة أخرى لاحقاً.', 'keyboard' => $this->assistantKeyboard()];
            }

            $current['last_update_id'] = $updateId;
            $current['last_response'] = $response;
            $this->putState($telegramId, $current);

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
    private function enter(int $updateId, int $telegramId): array
    {
        return $this->withAuthorizedContext($telegramId, null, function (User $account, int $patientId) use ($updateId, $telegramId): array {
            $previous = Cache::get($this->stateKey($telegramId));
            $contextToken = is_array($previous) && $this->stateMatchesContext($previous, $account, $patientId)
                ? ($previous['context_token'] ?? null) : null;
            $response = [
                'text' => 'أرسل سؤالك الصحي باللغة العربية. يمكنك استخدام /menu للعودة إلى القائمة أو إلغاء وضع المساعد.',
                'keyboard' => $this->assistantKeyboard(),
            ];
            $state = [
                'user_id' => (int) $account->getAuthIdentifier(),
                'patient_profile_id' => $patientId,
                'context_token' => is_string($contextToken) ? $contextToken : null,
                'last_update_id' => $updateId,
                'last_response' => $response,
            ];
            $this->putState($telegramId, $state);

            return $response;
        });
    }

    /** @return array{text: string, keyboard: ?array} */
    private function withAuthorizedContext(int $telegramId, ?array $expectedState, callable $operation): array
    {
        try {
            $userId = DB::table('telegram_accounts')->where('telegram_id', $telegramId)->value('user_id');
            $account = $userId === null ? null : User::query()->find((int) $userId);
            if ($account === null || $account->status !== 'active') {
                $this->forgetState($telegramId);

                return ['text' => 'يجب ربط حسابك النشط في سند أولاً لاستخدام المساعد الذكي.', 'keyboard' => null];
            }

            return $this->withPrincipal($account, function () use ($telegramId, $account, $expectedState, $operation): array {
                $selectedPatientId = DB::table('telegram_accounts')->where('user_id', $account->id)
                    ->value('selected_patient_profile_id');
                if ($selectedPatientId === null) {
                    $this->forgetState($telegramId);

                    return ['text' => 'اختر ملف المريض أولاً قبل استخدام المساعد الذكي.', 'keyboard' => $this->patientKeyboard()];
                }

                $selectedPatientId = (int) $selectedPatientId;
                if ($expectedState !== null && ! $this->stateMatchesContext($expectedState, $account, $selectedPatientId)) {
                    $this->forgetState($telegramId);

                    return $this->patientChangedResponse();
                }
                if (! DB::table('patient_profiles')->where('id', $selectedPatientId)->exists()
                    || ! $this->canViewPatient($account, $selectedPatientId)) {
                    DB::table('telegram_accounts')->where('user_id', $account->id)->update([
                        'selected_patient_profile_id' => null,
                        'updated_at' => now(),
                    ]);
                    $this->forgetState($telegramId);

                    return ['text' => 'لم يعد بإمكانك الوصول إلى الملف المحدد. اختر ملف مريض آخر.', 'keyboard' => $this->patientKeyboard()];
                }

                return $operation($account, $selectedPatientId);
            });
        } catch (Throwable) {
            $this->forgetState($telegramId);

            return ['text' => 'تعذر استخدام المساعد حالياً. حاول مرة أخرى لاحقاً.', 'keyboard' => $this->formatter->patientWorkspaceKeyboard()];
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

    /** @return array{text: string, keyboard: ?array} */
    private function formatAssistantResult(mixed $result): array
    {
        if (! is_array($result)) {
            return ['text' => 'تعذر إعداد إجابة مناسبة حالياً. أعد صياغة السؤال وحاول مرة أخرى.', 'keyboard' => $this->assistantKeyboard()];
        }
        if (($result['status'] ?? null) === 'completed'
            && is_string($result['explanation'] ?? null) && trim($result['explanation']) !== '') {
            return ['text' => trim($result['explanation']), 'keyboard' => $this->assistantKeyboard()];
        }
        if (($result['status'] ?? null) === 'error'
            && is_string($result['message'] ?? null) && trim($result['message']) !== '') {
            return ['text' => trim($result['message']), 'keyboard' => $this->assistantKeyboard()];
        }

        return ['text' => 'تعذر إعداد إجابة مناسبة حالياً. أعد صياغة السؤال وحاول مرة أخرى.', 'keyboard' => $this->assistantKeyboard()];
    }

    /** @return array{text: string, keyboard: ?array} */
    private function invalidQuestion(string $text): array
    {
        $message = mb_strlen($text, 'UTF-8') > 1000
            ? 'السؤال طويل. أرسله باللغة العربية وبحد أقصى 1000 حرف.'
            : 'أرسل سؤالك باللغة العربية وبحد أقصى 1000 حرف.';

        return ['text' => $message, 'keyboard' => $this->assistantKeyboard()];
    }

    /** @return array{text: string, keyboard: ?array} */
    private function expiredResponse(): array
    {
        return ['text' => 'انتهت جلسة المساعد الذكي. اختر المساعد الذكي من مساحة المريض للبدء من جديد.', 'keyboard' => $this->formatter->patientWorkspaceKeyboard()];
    }

    /** @return array{text: string, keyboard: ?array} */
    private function patientChangedResponse(): array
    {
        return ['text' => 'تغير ملف المريض المحدد أو لم يعد متاحاً. اختر الملف المطلوب وابدأ من جديد.', 'keyboard' => $this->patientKeyboard()];
    }

    private function assistantKeyboard(): array
    {
        return ['inline_keyboard' => [
            [['text' => '❌ إلغاء المساعد', 'callback_data' => 'assistant_cancel']],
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

    private function switchesFeature(string $callback): bool
    {
        return in_array($callback, [
            'bp', 'glucose', 'patients', 'patient_current', 'patient_change',
            'analytics', 'medications', 'notifications', 'reading_cancel', 'workspace', 'about',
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

    private function replayResponse(int $telegramId, int $updateId): ?array
    {
        $state = Cache::get($this->stateKey($telegramId));

        return is_array($state) && (int) ($state['last_update_id'] ?? 0) === $updateId
            && is_array($state['last_response'] ?? null) ? $state['last_response'] : null;
    }

    private function stateKey(int $telegramId): string
    {
        return 'telegram.assistant.'.$telegramId;
    }

    private function expiredMarkerKey(int $telegramId): string
    {
        return $this->stateKey($telegramId).'.expired-marker';
    }
}
