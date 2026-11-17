<?php

namespace App\Modules\UserManagement\Application;

use App\Modules\UserManagement\Domain\PatientNumberSequenceExhausted;
use App\Modules\UserManagement\Models\PatientNumberCounter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class PatientNumberAllocator
{
    private const MAX_SEQUENCE = 999999;

    public function reserve(): string
    {
        return DB::transaction(function (): string {
            $counter = PatientNumberCounter::query()
                ->where('sequence_name', 'patient')
                ->lockForUpdate()
                ->firstOrFail();

            $lastIssued = (int) $counter->last_issued_number;

            if ($lastIssued >= self::MAX_SEQUENCE) {
                try {
                    Log::channel(config('audit.operations_channel', 'operations'))->critical('usermanagement.patient_number_sequence_exhausted', [
                        'sequence_name' => 'patient',
                        'maximum_sequence' => self::MAX_SEQUENCE,
                    ]);
                } catch (Throwable) {
                    // The controlled exhaustion response remains authoritative if diagnostics fail.
                }

                throw new PatientNumberSequenceExhausted;
            }

            $next = $lastIssued + 1;
            $counter->last_issued_number = $next;
            $counter->updated_at = Carbon::now('UTC');
            $counter->save();

            return 'PAT-'.str_pad((string) $next, 6, '0', STR_PAD_LEFT);
        });
    }
}
