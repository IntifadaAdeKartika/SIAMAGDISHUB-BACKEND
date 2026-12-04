<?php

namespace App\Support;

use Illuminate\Support\Carbon;

final class AbsensiDateRange
{
    /**
     * @return array{0: Carbon, 1: Carbon}
     */
    public static function forDate(string $date): array
    {
        $start = Carbon::parse($date, 'Asia/Jakarta')->startOfDay();
        $end = $start->copy()->addDay();

        return [$start->utc(), $end->utc()];
    }

    /**
     * @return array{0: Carbon, 1: Carbon}
     */
    public static function today(): array
    {
        return self::forDate(self::todayDate());
    }

    public static function todayDate(): string
    {
        return Carbon::now('Asia/Jakarta')->toDateString();
    }
}
