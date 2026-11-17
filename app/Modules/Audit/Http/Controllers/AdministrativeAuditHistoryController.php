<?php

namespace App\Modules\Audit\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\AccessControl\Contracts\PermissionCheckContract;
use App\Modules\AccessControl\Permissions\ApprovedPermission;
use App\Modules\Audit\Contracts\AuditReader;
use App\Modules\Audit\Contracts\AuditRecorder;
use App\Modules\Audit\Data\AuditCategory;
use App\Modules\Audit\Data\AuditEvent;
use App\Modules\Audit\Data\AuditHistoryQuery;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

class AdministrativeAuditHistoryController extends Controller
{
    public function __construct(private readonly PermissionCheckContract $permissions) {}

    public function index(Request $request, AuditReader $reader, AuditRecorder $recorder): JsonResponse
    {
        abort_unless($this->permissions->allows($request->user(), ApprovedPermission::AUDIT_HISTORY_VIEW), 403);

        $filters = $request->validate([
            'from' => ['sometimes', 'nullable', 'date'],
            'to' => ['sometimes', 'nullable', 'date'],
            'event_type' => ['sometimes', 'nullable', 'string', 'max:100', 'regex:/^[a-z][a-z0-9]*(\.[a-z0-9_]+){1,5}$/'],
            'resource_type' => ['required_with:resource_id', 'nullable', 'string', 'in:personal_profile,patient_profile,caregiver_profile,profile_phone_number'],
            'resource_id' => ['required_with:resource_type', 'nullable', 'string', 'max:191'],
            'page' => ['sometimes', 'integer', 'min:1', 'max:1000000'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        if (isset($filters['from'], $filters['to'])
            && $this->dateBoundary($filters['from'], false) > $this->dateBoundary($filters['to'], true)) {
            throw ValidationException::withMessages(['to' => 'The end time must not precede the start time.']);
        }

        $query = new AuditHistoryQuery(
            from: isset($filters['from']) ? $this->dateBoundary($filters['from'], false) : null,
            to: isset($filters['to']) ? $this->dateBoundary($filters['to'], true) : null,
            eventType: $filters['event_type'] ?? null,
            resourceType: $filters['resource_type'] ?? null,
            resourceId: $filters['resource_id'] ?? null,
            page: $filters['page'] ?? 1,
            perPage: $filters['per_page'] ?? 25,
        );

        $results = $reader->administrativeHistory($query);
        $this->recordHistoryAccess($request, $recorder);

        return response()->json([
            'data' => $results->getCollection()->map(static function ($entry): array {
                $metadata = [];

                if ($entry->event_type === 'usermanagement.admin.profile_phone_number.deleted') {
                    $storedMetadata = is_array($entry->metadata) ? $entry->metadata : [];
                    $profileId = $storedMetadata['profile_id'] ?? null;
                    $outcome = $storedMetadata['outcome'] ?? null;

                    if (is_numeric($profileId) && in_array($outcome, ['success', 'failure'], true)) {
                        $metadata = ['profile_id' => (int) $profileId, 'outcome' => $outcome];
                    }
                }

                return [
                    'id' => $entry->getKey(),
                    'event_type' => $entry->event_type,
                    'category' => $entry->category,
                    'actor_type' => $entry->actor_type,
                    'actor_id' => $entry->actor_id,
                    'resource_type' => $entry->subject_type,
                    'resource_id' => $entry->subject_id,
                    'occurred_at' => $entry->occurred_at?->toISOString(),
                    'metadata' => $metadata,
                ];
            })->values()->all(),
            'meta' => [
                'current_page' => $results->currentPage(),
                'last_page' => $results->lastPage(),
                'per_page' => $results->perPage(),
                'total' => $results->total(),
            ],
        ]);
    }

    private function recordHistoryAccess(Request $request, AuditRecorder $recorder): void
    {
        try {
            $recorder->record(new AuditEvent(
                eventType: 'audit.admin.history.viewed',
                category: AuditCategory::Security,
                actorType: AuditEvent::ACTOR_USER,
                actorId: (int) $request->user()->getAuthIdentifier(),
                subjectType: null,
                subjectId: null,
                occurredAt: CarbonImmutable::now('UTC')->toDateTimeImmutable(),
            ));
        } catch (Throwable $exception) {
            try {
                Log::channel(config('audit.operations_channel', 'operations'))->error('audit.admin.history_access_record_failed', [
                    'actor_id' => (int) $request->user()->getAuthIdentifier(),
                    'exception_class' => $exception::class,
                ]);
            } catch (Throwable) {
                // The Audit module's established recorder policy is fail-open.
            }
        }
    }

    private function dateBoundary(string $value, bool $endOfDay): \DateTimeImmutable
    {
        $date = CarbonImmutable::parse($value)->utc();

        if ($endOfDay && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1) {
            $date = $date->endOfDay();
        }

        return $date->toDateTimeImmutable();
    }
}
