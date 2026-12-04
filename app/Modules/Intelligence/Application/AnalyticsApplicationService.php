<?php

namespace App\Modules\Intelligence\Application;

use App\Modules\HealthData\Application\HealthReadingManager;
use App\Modules\Intelligence\Exceptions\AnalyticsProcessingTimeoutException;
use App\Modules\Intelligence\Exceptions\AnalyticsResourceLimitException;
use App\Modules\Intelligence\Exceptions\AnalyticsServiceException;
use App\Modules\Intelligence\Exceptions\AssistantTurnDeadlineExceededException;
use App\Modules\Intelligence\Exceptions\InvalidAnalyticsSelectionException;
use App\Modules\Intelligence\Services\AnalyticsServiceClient;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Str;
use RuntimeException;

/** Authorized orchestration for building and submitting one analytics request. */
final class AnalyticsApplicationService implements AnalyticsConversationReceiver
{
    private const MAX_ANALYSIS_LOCAL_DAYS = 365;

    public function __construct(
        private readonly HealthReadingManager $healthReadingManager,
        private readonly AnalyticsReadingRepository $readings,
        private readonly AnalyticsRequestBuilder $requestBuilder,
        private readonly AnalyticsServiceClient $client,
    ) {}

    /**
     * @param  array{period: string, timezone: string, start_date?: ?string, end_date?: ?string, include_comparison?: bool}  $selection
     * @return array<string, mixed>
     */
    public function analyze(
        Authenticatable $principal,
        int $patientProfileId,
        array $selection,
        ?AssistantTurnDeadline $deadline = null,
        ?DateTimeImmutable $turnAsOf = null,
    ): array
    {
        [$selection, $zone] = $this->validateSelection($selection);
        $asOf = $turnAsOf === null
            ? CarbonImmutable::now('UTC')
            : CarbonImmutable::instance($turnAsOf)->setTimezone(new DateTimeZone('UTC'));
        $localAsOfDate = $asOf->setTimezone($zone)->format('Y-m-d');

        if ($selection['period'] === 'custom') {
            $startDate = $selection['start_date'];
            $endDate = $selection['end_date'];
            if ($startDate > $localAsOfDate) {
                throw new InvalidAnalyticsSelectionException('Custom period cannot start after the local as_of date.');
            }
        } else {
            $days = (int) substr($selection['period'], 0, -1);
            $endDate = $localAsOfDate;
            $startDate = $this->date($endDate)->modify('-'.($days - 1).' days')->format('Y-m-d');
        }

        if ($endDate >= '9999-12-31') {
            throw new InvalidAnalyticsSelectionException('Custom period boundaries are outside the supported date range.');
        }

        $currentStart = $this->localMidnightUtc($startDate, $zone);
        $nominalEnd = $this->localMidnightUtc($this->date($endDate)->modify('+1 day')->format('Y-m-d'), $zone);
        $this->assertPythonTimestampRange($currentStart, $nominalEnd);
        $currentEnd = $nominalEnd < $asOf ? $nominalEnd : $asOf;
        if ($currentEnd <= $currentStart) {
            throw new InvalidAnalyticsSelectionException('Current period must have positive elapsed duration.');
        }
        $currentWindow = ['start_utc' => $currentStart, 'end_utc' => $currentEnd];
        $currentReadingEnd = $turnAsOf === null ? $nominalEnd : $currentEnd;

        $comparisonWindow = null;
        if ($selection['include_comparison']) {
            if ($currentEnd < $nominalEnd) {
                $elapsed = $currentStart->diff($currentEnd);
                $comparisonEnd = $currentStart;
                $comparisonStart = $comparisonEnd->sub($elapsed);
            } else {
                $dayCount = (int) $this->date($startDate)->diff($this->date($endDate))->format('%a') + 1;
                $comparisonStartDate = $this->date($startDate)->modify('-'.$dayCount.' days')->format('Y-m-d');
                if (str_starts_with($comparisonStartDate, '0000')) {
                    throw new InvalidAnalyticsSelectionException('Comparison period is outside the supported date range.');
                }
                $comparisonStart = $this->localMidnightUtc($comparisonStartDate, $zone);
                $comparisonEnd = $currentStart;
            }
            $comparisonWindow = ['start_utc' => $comparisonStart, 'end_utc' => $comparisonEnd];
            $this->assertPythonTimestampRange($comparisonStart, $comparisonEnd);
        }

        $this->validateSupportedSpan($currentWindow, $comparisonWindow, $zone);

        // Authorization must complete before any retrieval query is issued.
        $this->healthReadingManager->authorize($principal, $patientProfileId);

        $currentPressure = $this->readings->bloodPressure($patientProfileId, $currentStart, $currentReadingEnd);
        $currentGlucose = $this->readings->bloodGlucose($patientProfileId, $currentStart, $currentReadingEnd);
        $comparisonPressure = $comparisonGlucose = null;
        if ($comparisonWindow !== null) {
            $comparisonPressure = $this->readings->bloodPressure(
                $patientProfileId, $comparisonWindow['start_utc'], $comparisonWindow['end_utc'],
            );
            $comparisonGlucose = $this->readings->bloodGlucose(
                $patientProfileId, $comparisonWindow['start_utc'], $comparisonWindow['end_utc'],
            );
        }

        foreach ([$currentPressure, $currentGlucose, $comparisonPressure, $comparisonGlucose] as $set) {
            if ($set !== null && count($set) > AnalyticsReadingRepository::MAX_READINGS_PER_SET) {
                throw new AnalyticsResourceLimitException('Selected readings exceed analytics service limits.');
            }
        }

        $build = $this->requestBuilder->build(
            requestId: (string) Str::uuid(),
            asOf: $asOf,
            selection: $selection,
            currentWindow: $currentWindow,
            currentReadingEnd: $currentReadingEnd,
            comparisonWindow: $comparisonWindow,
            currentPressure: $currentPressure,
            currentGlucose: $currentGlucose,
            comparisonPressure: $comparisonPressure,
            comparisonGlucose: $comparisonGlucose,
        );

        try {
            return $this->client->analyze($build['payload'], $deadline);
        } catch (AssistantTurnDeadlineExceededException $exception) {
            throw $exception;
        } catch (AnalyticsProcessingTimeoutException $exception) {
            throw $exception;
        } catch (RuntimeException $exception) {
            throw new AnalyticsServiceException('Analytics service request failed.', previous: $exception);
        }
    }

    /** @return array{0: array{period: string, timezone: string, start_date: ?string, end_date: ?string, include_comparison: bool}, 1: DateTimeZone} */
    private function validateSelection(array $selection): array
    {
        $allowedKeys = ['period', 'timezone', 'start_date', 'end_date', 'include_comparison'];
        if (array_diff(array_keys($selection), $allowedKeys) !== []
            || ! is_string($selection['period'] ?? null)
            || ! in_array($selection['period'], ['7d', '30d', '90d', 'custom'], true)
            || ! is_string($selection['timezone'] ?? null)
            || ! in_array($selection['timezone'], DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)
            || (array_key_exists('include_comparison', $selection) && ! is_bool($selection['include_comparison']))) {
            throw new InvalidAnalyticsSelectionException('Invalid analytics period selection.');
        }

        $startDate = $selection['start_date'] ?? null;
        $endDate = $selection['end_date'] ?? null;
        if ($selection['period'] === 'custom') {
            if (! is_string($startDate) || ! is_string($endDate) || $endDate < $startDate) {
                throw new InvalidAnalyticsSelectionException('Custom periods require valid inclusive start and end dates.');
            }
            $this->date($startDate);
            $this->date($endDate);
        } elseif ($startDate !== null || $endDate !== null) {
            throw new InvalidAnalyticsSelectionException('Preset periods do not accept custom dates.');
        }

        return [[
            'period' => $selection['period'],
            'timezone' => $selection['timezone'],
            'start_date' => $startDate,
            'end_date' => $endDate,
            'include_comparison' => $selection['include_comparison'] ?? false,
        ], new DateTimeZone($selection['timezone'])];
    }

    private function date(string $value): DateTimeImmutable
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1 || substr($value, 0, 4) === '0000') {
            throw new InvalidAnalyticsSelectionException('Custom dates must use valid YYYY-MM-DD calendar dates.');
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));
        $errors = DateTimeImmutable::getLastErrors();
        if ($date === false || $date->format('Y-m-d') !== $value
            || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            throw new InvalidAnalyticsSelectionException('Custom dates must use valid YYYY-MM-DD calendar dates.');
        }

        return $date;
    }

    private function localMidnightUtc(string $day, DateTimeZone $zone): DateTimeImmutable
    {
        $wall = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $day.' 00:00:00', new DateTimeZone('UTC'));
        if (str_starts_with($day, '0000') || $wall === false || $wall->format('Y-m-d H:i:s') !== $day.' 00:00:00') {
            throw new InvalidAnalyticsSelectionException('Period boundary could not be resolved.');
        }
        $wallTimestamp = $wall->getTimestamp();
        $transitions = $zone->getTransitions($wallTimestamp - 172_800, $wallTimestamp + 172_800);
        if ($transitions === false) {
            throw new InvalidAnalyticsSelectionException('Period timezone is unsupported.');
        }

        $candidates = [];
        foreach (array_unique(array_column($transitions, 'offset')) as $offset) {
            $instant = (new DateTimeImmutable('@'.($wallTimestamp - (int) $offset)))->setTimezone(new DateTimeZone('UTC'));
            if ($instant->setTimezone($zone)->format('Y-m-d H:i:s') === $day.' 00:00:00') {
                $candidates[$instant->getTimestamp()] = $instant;
            }
        }
        if ($candidates !== []) {
            ksort($candidates);

            return array_values($candidates)[0];
        }

        for ($i = 1; $i < count($transitions); $i++) {
            $oldOffset = (int) $transitions[$i - 1]['offset'];
            $newOffset = (int) $transitions[$i]['offset'];
            if ($newOffset <= $oldOffset) {
                continue;
            }
            $gapStart = (int) $transitions[$i]['ts'] + $oldOffset;
            $gapEnd = (int) $transitions[$i]['ts'] + $newOffset;
            if ($wallTimestamp < $gapStart || $wallTimestamp >= $gapEnd) {
                continue;
            }

            $low = $wallTimestamp - $newOffset;
            $high = $wallTimestamp - $oldOffset;
            if ($this->localDateAt($low, $zone) >= $day) {
                return (new DateTimeImmutable('@'.$low))->setTimezone(new DateTimeZone('UTC'));
            }
            while ($high - $low > 1) {
                $middle = intdiv($low + $high, 2);
                if ($this->localDateAt($middle, $zone) >= $day) {
                    $high = $middle;
                } else {
                    $low = $middle;
                }
            }

            return (new DateTimeImmutable('@'.$high))->setTimezone(new DateTimeZone('UTC'));
        }

        throw new InvalidAnalyticsSelectionException('Period local midnight does not resolve in the requested timezone.');
    }

    private function localDateAt(int $timestamp, DateTimeZone $zone): string
    {
        return (new DateTimeImmutable('@'.$timestamp))->setTimezone($zone)->format('Y-m-d');
    }

    private function assertPythonTimestampRange(DateTimeImmutable $start, DateTimeImmutable $end): void
    {
        foreach ([$start, $end] as $timestamp) {
            $year = $timestamp->format('Y');
            if (strlen($year) !== 4 || $year === '0000') {
                throw new InvalidAnalyticsSelectionException('Period UTC boundaries are outside the supported date range.');
            }
        }
    }

    private function validateSupportedSpan(array $currentWindow, ?array $comparisonWindow, DateTimeZone $zone): void
    {
        $start = $comparisonWindow['start_utc'] ?? $currentWindow['start_utc'];
        $end = $comparisonWindow === null || $currentWindow['end_utc'] > $comparisonWindow['end_utc']
            ? $currentWindow['end_utc']
            : $comparisonWindow['end_utc'];
        $day = $start->setTimezone($zone)->format('Y-m-d');
        $last = $end->setTimezone($zone)->format('Y-m-d');
        $covered = 0;
        while ($day <= $last) {
            $dayStart = $this->localMidnightUtc($day, $zone);
            $nextDay = $this->date($day)->modify('+1 day')->format('Y-m-d');
            $dayEnd = $this->localMidnightUtc($nextDay, $zone);
            if (max($start, $dayStart) < min($end, $dayEnd)) {
                $covered++;
                if ($covered > self::MAX_ANALYSIS_LOCAL_DAYS) {
                    throw new InvalidAnalyticsSelectionException('Analysis span exceeds the supported local-date limit.');
                }
            }
            $day = $nextDay;
        }
    }
}
