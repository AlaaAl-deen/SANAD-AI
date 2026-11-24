<?php

namespace App\Modules\HealthData\Application;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/** Resolves an explicitly offset measurement timestamp to trusted UTC storage values. */
final class MeasurementTimestampResolver
{
    private const TIMESTAMP_PATTERN = '/\A(?<year>\d{4})-(?<month>\d{2})-(?<day>\d{2})T(?<hour>[01]\d|2[0-3]):(?<minute>[0-5]\d):(?<second>[0-5]\d)(?<offset>Z|[+-](?:[01]\d|2[0-3]):[0-5]\d)\z/';

    /**
     * @return array{measured_at: string, measured_at_timezone: string}
     *
     * @throws InvalidArgumentException When either input is invalid or inconsistent.
     */
    public function resolve(mixed $measuredAt, mixed $measuredAtTimezone): array
    {
        if (! is_string($measuredAt) || $measuredAt === ''
            || ! is_string($measuredAtTimezone) || $measuredAtTimezone === '') {
            throw $this->invalidInput();
        }

        if (in_array($measuredAtTimezone, DateTimeZone::listIdentifiers(DateTimeZone::ALL), true) === false) {
            throw $this->invalidInput();
        }

        if (preg_match(self::TIMESTAMP_PATTERN, $measuredAt, $parts) !== 1
            || $parts['year'] < '1000'
            || $parts['offset'] === '-00:00') {
            throw $this->invalidInput();
        }

        $normalizedTimestamp = $parts['offset'] === 'Z'
            ? substr($measuredAt, 0, -1).'+00:00'
            : $measuredAt;

        try {
            $instant = DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i:sP', $normalizedTimestamp);
        } catch (\ValueError) {
            throw $this->invalidInput();
        }

        $parseErrors = DateTimeImmutable::getLastErrors();
        if ($instant === false
            || $instant->format('Y-m-d\\TH:i:sP') !== $normalizedTimestamp
            || ($parseErrors !== false && ($parseErrors['warning_count'] > 0 || $parseErrors['error_count'] > 0))) {
            throw $this->invalidInput();
        }

        $timezone = new DateTimeZone($measuredAtTimezone);
        if ($timezone->getOffset($instant) !== $instant->getOffset()) {
            throw $this->invalidInput();
        }

        $utcDateTime = $instant->setTimezone(new DateTimeZone('UTC'));
        $utcYear = (int) $utcDateTime->format('Y');
        $utcTimestamp = $utcDateTime->format('Y-m-d H:i:s');
        if ($utcYear < 1000 || $utcYear > 9999
            || $utcTimestamp < '1000-01-01 00:00:00' || $utcTimestamp > '9999-12-31 23:59:59') {
            throw $this->invalidInput();
        }

        return [
            'measured_at' => $utcTimestamp,
            'measured_at_timezone' => $measuredAtTimezone,
        ];
    }

    private function invalidInput(): InvalidArgumentException
    {
        return new InvalidArgumentException('Measurement timestamp or timezone is invalid.');
    }
}
