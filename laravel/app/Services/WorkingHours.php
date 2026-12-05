<?php

namespace App\Services;

use App\Models\Setting;
use Carbon\Carbon;

class WorkingHours
{
    /**
     * يدفع الموعد إلى أقرب وقت داخل ساعات العمل وخارج أيام الإجازة.
     */
    public static function shift(Carbon $at, ?array $cfg = null): Carbon
    {
        $cfg ??= Setting::all_values();
        $at = $at->copy();
        $start = (int) $cfg['work_start'];
        $end = (int) $cfg['work_end'];
        $weekend = collect(explode(',', (string) $cfg['weekend_days']))
            ->filter(fn ($d) => $d !== '')
            ->map(fn ($d) => (int) $d)
            ->all();

        if ($at->hour >= $end) {
            $at = $at->addDay()->setTime($start, 0);
        } elseif ($at->hour < $start) {
            $at = $at->setTime($start, 0);
        }

        // Carbon: dayOfWeekIso الاثنين=1..الأحد=7؛ نستخدم صيغة بايثون (الاثنين=0..الأحد=6) للتوافق مع الإعدادات
        while (in_array($at->dayOfWeekIso - 1, $weekend, true)) {
            $at = $at->addDay()->setTime($start, 0);
        }

        return $at;
    }
}
