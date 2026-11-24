<?php

namespace Tests\Unit\Modules\HealthData;

use App\Modules\HealthData\Application\MeasurementTimestampResolver;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MeasurementTimestampResolverTest extends TestCase
{
    public function test_it_normalizes_a_positive_offset_to_utc_and_preserves_the_iana_timezone(): void
    {
        $result = (new MeasurementTimestampResolver)->resolve('2026-01-15T09:30:00+03:00', 'Asia/Riyadh');

        $this->assertSame([
            'measured_at' => '2026-01-15 06:30:00',
            'measured_at_timezone' => 'Asia/Riyadh',
        ], $result);
    }

    public function test_it_normalizes_a_negative_offset_to_utc(): void
    {
        $result = (new MeasurementTimestampResolver)->resolve('2026-01-15T09:30:00-05:00', 'America/New_York');

        $this->assertSame('2026-01-15 14:30:00', $result['measured_at']);
        $this->assertSame('America/New_York', $result['measured_at_timezone']);
    }

    public function test_it_accepts_zulu_for_the_utc_timezone(): void
    {
        $result = (new MeasurementTimestampResolver)->resolve('2026-01-15T09:30:00Z', 'UTC');

        $this->assertSame([
            'measured_at' => '2026-01-15 09:30:00',
            'measured_at_timezone' => 'UTC',
        ], $result);
    }

    #[DataProvider('invalidInputs')]
    public function test_it_rejects_invalid_or_inconsistent_inputs(mixed $measuredAt, mixed $timezone): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new MeasurementTimestampResolver)->resolve($measuredAt, $timezone);
    }

    public static function invalidInputs(): iterable
    {
        yield 'missing timestamp' => [null, 'Asia/Riyadh'];
        yield 'empty timestamp' => ['', 'Asia/Riyadh'];
        yield 'non-string timestamp' => [123, 'Asia/Riyadh'];
        yield 'missing timezone' => ['2026-01-15T09:30:00+03:00', null];
        yield 'empty timezone' => ['2026-01-15T09:30:00+03:00', ''];
        yield 'non-string timezone' => ['2026-01-15T09:30:00+03:00', 3];
        yield 'missing offset' => ['2026-01-15T09:30:00', 'Asia/Riyadh'];
        yield 'invalid timezone' => ['2026-01-15T09:30:00+03:00', 'Invalid/Zone'];
        yield 'timezone abbreviation' => ['2026-01-15T09:30:00-05:00', 'EST'];
        yield 'fixed offset timezone' => ['2026-01-15T09:30:00+03:00', '+03:00'];
        yield 'offset mismatch' => ['2026-01-15T09:30:00+04:00', 'Asia/Riyadh'];
        yield 'negative zero offset' => ['2026-01-15T09:30:00-00:00', 'UTC'];
        yield 'fractional seconds' => ['2026-01-15T09:30:00.123+03:00', 'Asia/Riyadh'];
        yield 'invalid calendar date' => ['2026-02-30T09:30:00+03:00', 'Asia/Riyadh'];
        yield 'year zero' => ['0000-01-15T09:30:00+00:00', 'UTC'];
        yield 'input year below mysql minimum' => ['0999-12-31T23:59:59Z', 'UTC'];
        yield 'utc result below mysql minimum' => ['1000-01-01T00:00:00+01:00', 'Etc/GMT-1'];
        yield 'hour out of range' => ['2026-01-15T24:00:00+03:00', 'Asia/Riyadh'];
        yield 'minute out of range' => ['2026-01-15T09:60:00+03:00', 'Asia/Riyadh'];
        yield 'second out of range' => ['2026-01-15T09:30:60+03:00', 'Asia/Riyadh'];
        yield 'malformed timestamp' => ['not-a-timestamp', 'Asia/Riyadh'];
        yield 'bad offset syntax' => ['2026-01-15T09:30:00+0300', 'Asia/Riyadh'];
    }

    public function test_it_accepts_the_mysql_datetime_minimum_boundary(): void
    {
        $result = (new MeasurementTimestampResolver)->resolve('1000-01-01T00:00:00Z', 'UTC');

        $this->assertSame('1000-01-01 00:00:00', $result['measured_at']);
    }

    public function test_it_accepts_the_mysql_datetime_maximum_boundary(): void
    {
        $result = (new MeasurementTimestampResolver)->resolve('9999-12-31T23:59:59Z', 'UTC');

        $this->assertSame('9999-12-31 23:59:59', $result['measured_at']);
    }

    public function test_it_rejects_a_utc_conversion_into_year_10000(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new MeasurementTimestampResolver)->resolve('9999-12-31T23:59:59-01:00', 'Etc/GMT+1');
    }

    public function test_it_accepts_both_explicit_offsets_for_an_ambiguous_daylight_saving_time(): void
    {
        $resolver = new MeasurementTimestampResolver;

        $firstOccurrence = $resolver->resolve('2026-11-01T01:30:00-04:00', 'America/New_York');
        $secondOccurrence = $resolver->resolve('2026-11-01T01:30:00-05:00', 'America/New_York');

        $this->assertSame('2026-11-01 05:30:00', $firstOccurrence['measured_at']);
        $this->assertSame('2026-11-01 06:30:00', $secondOccurrence['measured_at']);
    }

    public function test_it_rejects_nonexistent_daylight_saving_local_times(): void
    {
        $resolver = new MeasurementTimestampResolver;

        foreach (['-05:00', '-04:00'] as $offset) {
            try {
                $resolver->resolve('2026-03-08T02:30:00'.$offset, 'America/New_York');
                $this->fail('A nonexistent New York local time must be rejected.');
            } catch (InvalidArgumentException) {
                $this->assertTrue(true);
            }
        }
    }
}
