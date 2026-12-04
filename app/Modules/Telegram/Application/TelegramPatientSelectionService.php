<?php

namespace App\Modules\Telegram\Application;

use App\Models\User;
use App\Modules\CareNetwork\Contracts\ActiveLinkedPatientReferenceContract;
use App\Modules\CareNetwork\Contracts\PatientDataAccessContract;
use App\Modules\CareNetwork\Domain\PermissionGroup;
use App\Modules\UserManagement\Contracts\PatientDirectoryReadContract;
use App\Modules\UserManagement\Data\PatientDirectoryEntry;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Throwable;

final class TelegramPatientSelectionService
{
    public function __construct(
        private readonly PatientDirectoryReadContract $directory,
        private readonly ActiveLinkedPatientReferenceContract $linkedPatients,
        private readonly PatientDataAccessContract $access,
        private readonly TelegramMessageFormatter $formatter,
    ) {}

    /** @return array{text: string, keyboard: ?array} */
    public function view(int $telegramId): array
    {
        $account = $this->accountFor($telegramId);
        if ($account === null) {
            return ['text' => 'يجب ربط حسابك في سند أولاً قبل اختيار ملف المريض.', 'keyboard' => null];
        }

        return $this->withPrincipal($account, function () use ($account): array {
            $profiles = $this->eligibleProfiles($account);
            if ($profiles === []) {
                DB::table('telegram_accounts')->where('user_id', $account->id)->update([
                    'selected_patient_profile_id' => null, 'updated_at' => now(),
                ]);

                return ['text' => 'لا توجد ملفات مرضى متاحة لحسابك حالياً.', 'keyboard' => $this->formatter->linkedMainMenu()];
            }

            if (count($profiles) === 1) {
                $profile = $profiles[0];
                DB::table('telegram_accounts')->where('user_id', $account->id)->update([
                    'selected_patient_profile_id' => $profile->patientProfileId, 'updated_at' => now(),
                ]);

                $workspace = $this->formatter->patientWorkspace($profile->fullName);

                return ['text' => 'تم اختيار ملف المريض: '.$profile->fullName."\n\n".$workspace['text'], 'keyboard' => $workspace['keyboard']];
            }

            $selectedId = DB::table('telegram_accounts')->where('user_id', $account->id)->value('selected_patient_profile_id');
            $selected = null;
            foreach ($profiles as $profile) {
                if ((int) $profile->patientProfileId === (int) $selectedId) {
                    $selected = $profile;
                    break;
                }
            }
            if ($selectedId !== null && $selected === null) {
                DB::table('telegram_accounts')->where('user_id', $account->id)->update([
                    'selected_patient_profile_id' => null, 'updated_at' => now(),
                ]);
            }

            $rows = $this->selectionRows($profiles, $selected?->patientProfileId);
            $rows[] = [$this->formatter->workspaceBackButton()];
            $rows[] = [$this->formatter->mainMenuButton()];

            return [
                'text' => $selected === null ? 'اختر ملف المريض الذي تريد استخدامه:' : 'الملف المحدد حالياً: '.$selected->fullName."\nيمكنك اختيار ملف آخر:",
                'keyboard' => ['inline_keyboard' => $rows],
            ];
        });
    }

    /** @return array{text: string, keyboard: ?array} */
    public function workspace(int $telegramId): array
    {
        $account = $this->accountFor($telegramId);
        if ($account === null) {
            return ['text' => 'يجب ربط حسابك في سند أولاً قبل استخدام مساحة المريض.', 'keyboard' => null];
        }

        return $this->withPrincipal($account, function () use ($account): array {
            $profiles = $this->eligibleProfiles($account);
            if ($profiles === []) {
                DB::table('telegram_accounts')->where('user_id', $account->id)->update([
                    'selected_patient_profile_id' => null, 'updated_at' => now(),
                ]);

                return ['text' => 'لا توجد ملفات مرضى متاحة لحسابك حالياً.', 'keyboard' => $this->formatter->linkedMainMenu()];
            }

            $selectedId = DB::table('telegram_accounts')->where('user_id', $account->id)->value('selected_patient_profile_id');
            $selected = null;
            foreach ($profiles as $profile) {
                if ((int) $profile->patientProfileId === (int) $selectedId) {
                    $selected = $profile;
                    break;
                }
            }

            if ($selectedId !== null && $selected === null) {
                DB::table('telegram_accounts')->where('user_id', $account->id)->update([
                    'selected_patient_profile_id' => null, 'updated_at' => now(),
                ]);
            }

            if ($selected === null && count($profiles) === 1) {
                $selected = $profiles[0];
                DB::table('telegram_accounts')->where('user_id', $account->id)->update([
                    'selected_patient_profile_id' => $selected->patientProfileId, 'updated_at' => now(),
                ]);
            }

            if ($selected === null) {
                $rows = $this->selectionRows($profiles, null);
                $rows[] = [$this->formatter->mainMenuButton()];

                return ['text' => 'اختر ملف المريض الذي تريد استخدامه:', 'keyboard' => ['inline_keyboard' => $rows]];
            }

            return $this->formatter->patientWorkspace($selected->fullName);
        });
    }

    /** @return array{text: string, keyboard: ?array} */
    public function select(int $telegramId, int $patientProfileId): array
    {
        $account = $this->accountFor($telegramId);
        if ($account === null) {
            return ['text' => 'يجب ربط حسابك في سند أولاً قبل اختيار ملف المريض.', 'keyboard' => null];
        }

        return $this->withPrincipal($account, function () use ($account, $patientProfileId): array {
            foreach ($this->eligibleProfiles($account) as $profile) {
                if ($profile->patientProfileId === $patientProfileId) {
                    DB::table('telegram_accounts')->where('user_id', $account->id)->update([
                        'selected_patient_profile_id' => $profile->patientProfileId, 'updated_at' => now(),
                    ]);

                    $workspace = $this->formatter->patientWorkspace($profile->fullName);

                    return ['text' => 'تم اختيار ملف المريض: '.$profile->fullName."\n\n".$workspace['text'], 'keyboard' => $workspace['keyboard']];
                }
            }

            return [
                'text' => 'تعذر اختيار هذا الملف. قد يكون الخيار قديماً أو لم يعد متاحاً. اعرض الملفات المتاحة وحاول مرة أخرى.',
                'keyboard' => ['inline_keyboard' => [[$this->formatter->patientChangeButton()], [$this->formatter->mainMenuButton()]]],
            ];
        });
    }

    /** @param list<PatientDirectoryEntry> $profiles
     *  @return list<list<array{text: string, callback_data: string}>>
     */
    private function selectionRows(array $profiles, ?int $selectedId): array
    {
        $rows = [];
        foreach ($profiles as $profile) {
            $label = '👤 '.$profile->fullName;
            if ($selectedId !== null && $profile->patientProfileId === $selectedId) {
                $label .= ' ✓';
            }
            $rows[] = [['text' => $label, 'callback_data' => 'patient_select:'.$profile->patientProfileId]];
        }

        return $rows;
    }

    private function accountFor(int $telegramId): ?User
    {
        $userId = DB::table('telegram_accounts')->where('telegram_id', $telegramId)->value('user_id');
        if ($userId === null) {
            return null;
        }

        $user = User::query()->find((int) $userId);

        return $user !== null && $user->status === 'active' ? $user : null;
    }

    /** @return list<PatientDirectoryEntry> */
    private function eligibleProfiles(User $account): array
    {
        $accountId = (int) $account->getAuthIdentifier();
        $candidates = $this->directory->ownedOrRepresentedForAccount($accountId);
        $linkedIds = array_map(static fn ($reference): int => $reference->patientProfileId, $this->linkedPatients->forCaregiverAccount($accountId));
        $candidates = [...$candidates, ...$this->directory->forPatientProfileIds($linkedIds)];

        $unique = [];
        foreach ($candidates as $candidate) {
            $unique[$candidate->patientProfileId] = $candidate;
        }

        return array_values(array_filter($unique, function (PatientDirectoryEntry $profile) use ($account): bool {
            if ($this->access->allowsPatientSelfAccess($account, $profile->patientProfileId)) {
                return true;
            }
            foreach ([PermissionGroup::HealthDataView, PermissionGroup::HealthDataRecord] as $permission) {
                if ($this->access->allowsCaregiverPermission($account, $profile->patientProfileId, $permission)) {
                    return true;
                }
            }

            return false;
        }));
    }

    private function withPrincipal(User $account, callable $callback): mixed
    {
        $previous = Auth::user();
        Auth::setUser($account);
        try {
            return $callback();
        } catch (Throwable) {
            return ['text' => 'تعذر تحميل ملفات المرضى حالياً. حاول مرة أخرى لاحقاً.', 'keyboard' => null];
        } finally {
            if ($previous instanceof \Illuminate\Contracts\Auth\Authenticatable) {
                Auth::setUser($previous);
            } else {
                Auth::forgetGuards();
            }
        }
    }
}
