<?php

namespace App\Domain\Sales;

use App\Models\BusinessProfile;
use Carbon\CarbonImmutable;

final class OperationalWeek
{
    public const START_DAY = CarbonImmutable::FRIDAY; // Friday 00:00:00 -> Thursday 23:59:59

    public static function timezone(?string $tz = null): string
    {
        if (is_string($tz) && $tz !== '') {
            return $tz;
        }

        try {
            $profileTz = BusinessProfile::current()->timezone;
            if (is_string($profileTz) && $profileTz !== '') {
                return $profileTz;
            }
        } catch (\Throwable) {
            // Fallback during migrations or CLI before profile exists
        }

        return 'America/Santo_Domingo';
    }

    /**
     * @return array{
     *   week_key: string,
     *   start_local: CarbonImmutable,
     *   end_local: CarbonImmutable,
     *   start_db: CarbonImmutable,
     *   end_db: CarbonImmutable,
     *   from: string,
     *   to: string,
     *   label: string,
     *   timezone: string,
     * }
     */
    public static function forDate(CarbonImmutable $dateTime, ?string $tz = null): array
    {
        $zone = self::timezone($tz);
        $dbTz = (string) config('app.timezone', 'UTC');
        $local = $dateTime->setTimezone($zone);
        $daysSinceFriday = ($local->dayOfWeek - self::START_DAY + 7) % 7;
        $startLocal = $local->subDays($daysSinceFriday)->startOfDay();
        $endLocal = $startLocal->addDays(6)->endOfDay();

        return [
            'week_key' => $startLocal->format('Y-m-d'),
            'start_local' => $startLocal,
            'end_local' => $endLocal,
            'start_db' => $startLocal->setTimezone($dbTz),
            'end_db' => $endLocal->setTimezone($dbTz),
            'from' => $startLocal->format('Y-m-d'),
            'to' => $endLocal->format('Y-m-d'),
            'label' => self::formatRangeLabel($startLocal, $endLocal),
            'timezone' => $zone,
        ];
    }

    public static function current(?string $tz = null): array
    {
        $zone = self::timezone($tz);

        return self::forDate(CarbonImmutable::now($zone), $zone);
    }

    public static function fromWeekKey(string $weekKey, ?string $tz = null): array
    {
        $zone = self::timezone($tz);
        $parsed = CarbonImmutable::createFromFormat('!Y-m-d', $weekKey, $zone);

        return self::forDate($parsed, $zone);
    }

    public static function formatRangeLabel(CarbonImmutable $startLocal, CarbonImmutable $endLocal): string
    {
        $months = [1 => 'ene', 2 => 'feb', 3 => 'mar', 4 => 'abr', 5 => 'may', 6 => 'jun', 7 => 'jul', 8 => 'ago', 9 => 'sep', 10 => 'oct', 11 => 'nov', 12 => 'dic'];
        $s = $startLocal->day.' '.($months[$startLocal->month] ?? $startLocal->format('M'));
        $e = $endLocal->day.' '.($months[$endLocal->month] ?? $endLocal->format('M'));

        return "Vie {$s} – Jue {$e}";
    }
}
