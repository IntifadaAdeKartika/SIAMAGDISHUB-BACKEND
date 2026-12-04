<?php

namespace Tests\Unit;

use App\Support\AbsensiDateRange;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AbsensiDateRangeTest extends TestCase
{
    #[DataProvider('jakartaMidnightBoundaries')]
    public function test_today_range_tracks_wib_midnight(string $utcNow, string $localDate, string $utcStart, string $utcEnd): void
    {
        $this->travelTo($utcNow);

        $this->assertSame($localDate, AbsensiDateRange::todayDate());
        [$start, $end] = AbsensiDateRange::today();
        $this->assertSame($utcStart, $start->format('Y-m-d H:i:s'));
        $this->assertSame($utcEnd, $end->format('Y-m-d H:i:s'));
    }

    public static function jakartaMidnightBoundaries(): array
    {
        return [
            '23:59 WIB' => ['2026-11-30 16:59:00', '2026-11-30', '2026-11-29 17:00:00', '2026-11-30 17:00:00'],
            '00:00 WIB' => ['2026-11-30 17:00:00', '2026-12-01', '2026-11-30 17:00:00', '2026-12-01 17:00:00'],
            '00:01 WIB' => ['2026-11-30 17:01:00', '2026-12-01', '2026-11-30 17:00:00', '2026-12-01 17:00:00'],
        ];
    }
}
