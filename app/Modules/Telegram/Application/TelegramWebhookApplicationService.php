<?php

namespace App\Modules\Telegram\Application;

use App\Modules\Telegram\Services\TelegramApiClient;
use App\Modules\Telegram\Models\TelegramUpdateReceipt;
use Illuminate\Support\Facades\DB;
use Throwable;

final class TelegramWebhookApplicationService
{
    private const PROCESSING_LEASE_SECONDS = 60;

    public function __construct(
        private readonly TelegramApiClient $telegram,
        private readonly TelegramMessageFormatter $formatter,
        private readonly TelegramAccountLinkingService $linking,
        private readonly TelegramPatientSelectionService $patientSelection,
        private readonly TelegramHealthReadingService $healthReadings,
        private readonly TelegramAssistantService $assistant,
        private readonly TelegramAnalyticsService $analytics,
    ) {}

    /** Returns processed, already_processed, busy, or failed. */
    public function handle(array $update): string
    {
        $now = now();
        $claimToken = bin2hex(random_bytes(32));
        try {
            DB::table('telegram_update_receipts')->insertOrIgnore([
                'update_id' => $update['update_id'],
                'status' => TelegramUpdateReceipt::STATUS_PENDING,
                'attempt_count' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            // One conditional UPDATE is the claim CAS. The primary key handles
            // concurrent first inserts; this predicate arbitrates every claim.
            $claimed = DB::table('telegram_update_receipts')
                ->where('update_id', $update['update_id'])
                ->where(function ($query) use ($now): void {
                    $query->whereIn('status', [TelegramUpdateReceipt::STATUS_PENDING, TelegramUpdateReceipt::STATUS_FAILED])
                        ->orWhere(function ($expired) use ($now): void {
                            $expired->where('status', TelegramUpdateReceipt::STATUS_PROCESSING)
                                ->where('claimed_at', '<=', $now->copy()->subSeconds(self::PROCESSING_LEASE_SECONDS));
                        });
                })
                ->update([
                    'status' => TelegramUpdateReceipt::STATUS_PROCESSING,
                    'claim_token' => $claimToken,
                    'attempt_count' => DB::raw('attempt_count + 1'),
                    'claimed_at' => $now,
                    'error_category' => null,
                    'updated_at' => $now,
                ]);
            if ($claimed !== 1) {
                $status = DB::table('telegram_update_receipts')->where('update_id', $update['update_id'])->value('status');

                return $status === TelegramUpdateReceipt::STATUS_PROCESSED ? 'already_processed' : 'busy';
            }
        } catch (Throwable) {
            return 'failed';
        }

        try {
            $receipt = $this->ownedReceipt($update['update_id'], $claimToken);
            if ($receipt === null) {
                return 'stale';
            }
            if ($update['type'] === 'message') {
                $text = trim($update['text']);
                $directMenuResponse = null;
                if (isset($update['telegram_id']) && in_array(mb_strtolower($text), ['/menu', 'menu', 'القائمة'], true)) {
                    $this->analytics->handleText($update['update_id'], $update['telegram_id'], $text);
                    $this->assistant->handleText($update['update_id'], $update['telegram_id'], $text);
                    $this->healthReadings->clearForNavigation($update['telegram_id']);
                    if (DB::table('telegram_accounts')->where('telegram_id', $update['telegram_id'])->exists()) {
                        $directMenuResponse = ['text' => 'القائمة الرئيسية:', 'keyboard' => $this->formatter->linkedMainMenu()];
                    }
                }
                $analyticsResponse = $directMenuResponse ?? (isset($update['telegram_id'])
                    ? $this->analytics->handleText($update['update_id'], $update['telegram_id'], $update['text'])
                    : null);
                $assistantResponse = $analyticsResponse === null && isset($update['telegram_id'])
                    ? $this->assistant->handleText($update['update_id'], $update['telegram_id'], $update['text'])
                    : null;
                if ($analyticsResponse !== null) {
                    if (! $this->telegram->sendMessageChunked($update['chat_id'], $analyticsResponse['text'], $analyticsResponse['keyboard'])) {
                        return $this->fail($update['update_id'], $claimToken, 'telegram_delivery_failed');
                    }
                    if (! $this->updateOwned($update['update_id'], $claimToken, ['response_sent_at' => now(), 'updated_at' => now()])) {
                        return 'stale';
                    }
                    $this->analytics->deliverySucceeded($update['telegram_id'], $update['update_id']);
                } elseif ($assistantResponse !== null) {
                    if (! $this->telegram->sendMessageChunked($update['chat_id'], $assistantResponse['text'], $assistantResponse['keyboard'])) {
                        return $this->fail($update['update_id'], $claimToken, 'telegram_delivery_failed');
                    }
                    if (! $this->updateOwned($update['update_id'], $claimToken, ['response_sent_at' => now(), 'updated_at' => now()])) {
                        return 'stale';
                    }
                    $this->assistant->deliverySucceeded($update['telegram_id'], $update['update_id']);
                }
                $healthResponse = $analyticsResponse === null && $assistantResponse === null && isset($update['telegram_id'])
                    ? $this->healthReadings->handleText($update['update_id'], $update['telegram_id'], $update['text'])
                    : null;
                if ($analyticsResponse === null && $assistantResponse === null && $healthResponse !== null) {
                    if (! $this->telegram->sendMessage($update['chat_id'], $healthResponse['text'], $healthResponse['keyboard'])) {
                        return $this->fail($update['update_id'], $claimToken, 'telegram_delivery_failed');
                    }
                    if (! $this->updateOwned($update['update_id'], $claimToken, ['response_sent_at' => now(), 'updated_at' => now()])) {
                        return 'stale';
                    }
                    $this->healthReadings->deliverySucceeded($update['telegram_id'], $update['update_id']);
                } elseif ($analyticsResponse === null && $assistantResponse === null && preg_match('/^\/start(?:@[^\s]+)?(?:\s+(.+))?$/u', $update['text'], $startMatch) === 1
                    && $receipt->response_sent_at === null) {
                    $payload = trim($startMatch[1] ?? '');
                    $linked = $payload !== '' && $this->linking->completeWithToken($update['telegram_id'], $payload);
                    if ($linked) {
                        $postLink = $this->postLinkResponse($update['telegram_id']);
                        $message = $postLink['text'];
                        $keyboard = $postLink['keyboard'];
                    } else {
                        $message = $payload !== '' ? 'تعذر التحقق من رابط الربط أو انتهت صلاحيته. أنشئ عملية ربط جديدة من حسابك.' : '';
                        $keyboard = null;
                    }
                    if ($payload === '') {
                        $isLinked = isset($update['telegram_id'])
                            && DB::table('telegram_accounts')->where('telegram_id', $update['telegram_id'])->exists();
                        if ($isLinked) {
                            $message = $this->formatter->linkedWelcome();
                            $keyboard = $this->formatter->linkedMainMenu();
                        } else {
                            $message = $this->formatter->unlinkedOnboarding();
                            $keyboard = $this->formatter->unlinkedOnboardingKeyboard();
                        }
                    }
                    if (! $this->telegram->sendMessage($update['chat_id'], $message, $keyboard)) {
                        return $this->fail($update['update_id'], $claimToken, 'telegram_delivery_failed');
                    }
                    if (! $this->updateOwned($update['update_id'], $claimToken, [
                        'response_sent_at' => now(), 'updated_at' => now(),
                    ])) {
                        return 'stale';
                    }
                } elseif ($analyticsResponse === null && $assistantResponse === null && preg_match('/\A[0-9]{6}\z/D', trim($update['text'])) === 1 && $receipt->response_sent_at === null) {
                    $linked = $this->linking->completeWithOtp($update['telegram_id'], trim($update['text']));
                    if (! $linked) {
                        $this->linking->failedAttemptForOtp(trim($update['text']));
                    }
                    $postLink = $linked ? $this->postLinkResponse($update['telegram_id']) : null;
                    $message = $postLink['text'] ?? 'الرمز غير صالح أو انتهت صلاحيته. اطلب رمزاً جديداً من صفحة الملف الشخصي في سند.';
                    if (! $this->telegram->sendMessage($update['chat_id'], $message, $postLink['keyboard'] ?? null)) {
                        return $this->fail($update['update_id'], $claimToken, 'telegram_delivery_failed');
                    }
                    if (! $this->updateOwned($update['update_id'], $claimToken, ['response_sent_at' => now(), 'updated_at' => now()])) {
                        return 'stale';
                    }
                } elseif ($analyticsResponse === null && $assistantResponse === null && $receipt->response_sent_at === null) {
                    if (! $this->telegram->sendMessage($update['chat_id'], 'لربط تيليجرام، ابدأ العملية من صفحة الملف الشخصي في سند ثم أرسل رمز التحقق المكوّن من ستة أرقام.')) {
                        return $this->fail($update['update_id'], $claimToken, 'telegram_delivery_failed');
                    }
                    if (! $this->updateOwned($update['update_id'], $claimToken, ['response_sent_at' => now(), 'updated_at' => now()])) {
                        return 'stale';
                    }
                }
            } else {
                if ($receipt->callback_acknowledged_at === null) {
                    $acknowledged = $this->telegram->answerCallbackQuery($update['callback_id']);
                    if ($acknowledged) {
                        if (! $this->updateOwned($update['update_id'], $claimToken, [
                            'callback_acknowledged_at' => now(), 'updated_at' => now(),
                        ])) {
                            return 'stale';
                        }
                    } elseif (! $this->ownsClaim($update['update_id'], $claimToken)) {
                        return 'stale';
                    }
                }
                // Always attempt the actual callback response independently of acknowledgement.
                $receipt = $this->ownedReceipt($update['update_id'], $claimToken);
                if ($receipt === null) {
                    return 'stale';
                }
                if ($receipt->response_sent_at === null) {
                    $callback = $update['callback_data'];
                    if (isset($update['telegram_id'])
                        && preg_match('/\Areading_(?:glucose_unit|context|skip)(?::|\z)/', $callback) !== 1) {
                        $this->healthReadings->clearForNavigation($update['telegram_id']);
                    }
                    if (isset($update['telegram_id'])
                        && in_array($callback, ['workspace', 'main_menu', 'menu', 'medications', 'notifications', 'about'], true)) {
                        // Navigation exits feature states, including when a dedicated
                        // navigation response would otherwise short-circuit dispatch.
                        $this->analytics->handleCallback($update['update_id'], $update['telegram_id'], $callback);
                        $this->assistant->handleCallback($update['update_id'], $update['telegram_id'], $callback);
                    }
                    $navigationResponse = match ($callback) {
                        'workspace' => $this->patientSelection->workspace($update['telegram_id']),
                        'main_menu', 'menu' => DB::table('telegram_accounts')->where('telegram_id', $update['telegram_id'])->exists()
                            ? ['text' => 'القائمة الرئيسية:', 'keyboard' => $this->formatter->linkedMainMenu()]
                            : null,
                        'medications', 'notifications' => [
                            'text' => $this->formatter->placeholder($callback),
                            'keyboard' => DB::table('telegram_accounts')->where('telegram_id', $update['telegram_id'])->exists()
                                ? $this->formatter->patientWorkspaceKeyboard()
                                : $this->formatter->unlinkedOnboardingKeyboard(),
                        ],
                        'link_manual' => [
                            'text' => $this->formatter->manualLinkPrompt(),
                            'keyboard' => $this->formatter->manualLinkKeyboard(),
                        ],
                        'link_onboarding' => [
                            'text' => $this->formatter->unlinkedOnboarding(),
                            'keyboard' => $this->formatter->unlinkedOnboardingKeyboard(),
                        ],
                        'about' => [
                            'text' => $this->formatter->about(),
                            'keyboard' => isset($update['telegram_id'])
                                && DB::table('telegram_accounts')->where('telegram_id', $update['telegram_id'])->exists()
                                ? $this->formatter->linkedMainMenu()
                                : $this->formatter->unlinkedOnboardingKeyboard(),
                        ],
                        default => null,
                    };
                    $analyticsResponse = $navigationResponse === null && isset($update['telegram_id'])
                        ? $this->analytics->handleCallback($update['update_id'], $update['telegram_id'], $callback)
                        : null;
                    $assistantResponse = $analyticsResponse === null && isset($update['telegram_id'])
                        ? $this->assistant->handleCallback($update['update_id'], $update['telegram_id'], $callback)
                        : null;
                    $healthResponse = $analyticsResponse === null && $assistantResponse === null && isset($update['telegram_id'])
                        ? $this->healthReadings->handleCallback($update['update_id'], $update['telegram_id'], $callback)
                        : null;
                    if ($navigationResponse !== null) {
                        $message = $navigationResponse['text'];
                        $keyboard = $navigationResponse['keyboard'];
                    } elseif ($analyticsResponse !== null) {
                        $message = $analyticsResponse['text'];
                        $keyboard = $analyticsResponse['keyboard'];
                    } elseif ($assistantResponse !== null) {
                        $message = $assistantResponse['text'];
                        $keyboard = $assistantResponse['keyboard'];
                    } elseif ($healthResponse !== null) {
                        $message = $healthResponse['text'];
                        $keyboard = $healthResponse['keyboard'];
                    } elseif (in_array($callback, ['patients', 'patient_change', 'patient_current'], true)) {
                        $selection = $this->patientSelection->view($update['telegram_id']);
                        $message = $selection['text'];
                        $keyboard = $selection['keyboard'];
                    } elseif (preg_match('/\Apatient_select:([1-9][0-9]{0,18})\z/D', $callback, $selectionMatch) === 1) {
                        $selection = $this->patientSelection->select($update['telegram_id'], (int) $selectionMatch[1]);
                        $message = $selection['text'];
                        $keyboard = $selection['keyboard'];
                    } else {
                        $message = $this->formatter->placeholder($callback);
                        $keyboard = $this->formatter->menu();
                    }
                    $delivered = $analyticsResponse !== null || $assistantResponse !== null
                        ? $this->telegram->sendMessageChunked($update['chat_id'], $message, $keyboard)
                        : $this->telegram->sendMessage($update['chat_id'], $message, $keyboard);
                    if (! $delivered) {
                        return $this->fail($update['update_id'], $claimToken, 'telegram_delivery_failed');
                    }
                    if (! $this->updateOwned($update['update_id'], $claimToken, [
                        'response_sent_at' => now(), 'updated_at' => now(),
                    ])) {
                        return 'stale';
                    }
                    if ($analyticsResponse !== null && isset($update['telegram_id'])) {
                        $this->analytics->deliverySucceeded($update['telegram_id'], $update['update_id']);
                    } elseif ($assistantResponse !== null && isset($update['telegram_id'])) {
                        $this->assistant->deliverySucceeded($update['telegram_id'], $update['update_id']);
                    } elseif ($healthResponse !== null && isset($update['telegram_id'])) {
                        $this->healthReadings->deliverySucceeded($update['telegram_id'], $update['update_id']);
                    }
                }
                $receipt = $this->ownedReceipt($update['update_id'], $claimToken);
                if ($receipt === null) {
                    return 'stale';
                }
                if ($receipt->callback_acknowledged_at === null) {
                    return $this->fail($update['update_id'], $claimToken, 'telegram_acknowledgement_failed');
                }
            }

            $processed = $this->updateOwned($update['update_id'], $claimToken, [
                'status' => TelegramUpdateReceipt::STATUS_PROCESSED,
                'processed_at' => now(),
                'error_category' => null,
                'updated_at' => now(),
            ]);
            if (! $processed) {
                return 'stale';
            }

            return 'processed';
        } catch (Throwable) {
            return $this->fail($update['update_id'], $claimToken, 'processing_error');
        }
    }

    private function ownedReceipt(int $updateId, string $claimToken): ?object
    {
        return DB::table('telegram_update_receipts')
            ->where('update_id', $updateId)
            ->where('claim_token', $claimToken)
            ->where('status', TelegramUpdateReceipt::STATUS_PROCESSING)
            ->first();
    }

    private function ownsClaim(int $updateId, string $claimToken): bool
    {
        return DB::table('telegram_update_receipts')
            ->where('update_id', $updateId)
            ->where('claim_token', $claimToken)
            ->where('status', TelegramUpdateReceipt::STATUS_PROCESSING)
            ->exists();
    }

    private function updateOwned(int $updateId, string $claimToken, array $values): bool
    {
        return DB::table('telegram_update_receipts')
            ->where('update_id', $updateId)
            ->where('claim_token', $claimToken)
            ->where('status', TelegramUpdateReceipt::STATUS_PROCESSING)
            ->update($values) === 1;
    }

    private function fail(int $updateId, string $claimToken, string $category): string
    {
        try {
            $this->updateOwned($updateId, $claimToken, [
                'status' => TelegramUpdateReceipt::STATUS_FAILED,
                'error_category' => $category,
                'updated_at' => now(),
            ]);
        } catch (Throwable) {
            // Keep failure details, update payloads, and claim tokens out of logs and responses.
        }

        return 'failed';
    }

    /** @return array{text: string, keyboard: ?array} */
    private function postLinkResponse(int $telegramId): array
    {
        $selection = $this->patientSelection->view($telegramId);

        return [
            'text' => 'تم ربط حسابك في سند بنجاح.'."\n\n".$selection['text'],
            'keyboard' => $selection['keyboard'],
        ];
    }
}
