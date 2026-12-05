<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Setting extends Model
{
    public $timestamps = false;
    protected $primaryKey = 'key';
    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = ['key', 'value'];

    public const DEFAULTS = [
        'reply_delay_minutes' => 120,
        'next_mission_gap_minutes' => 15,
        'work_start' => 9,
        'work_end' => 17,
        'weekend_days' => '4,5',
        'instant_mode' => 0,
    ];

    /**
     * زينة البريد المشتركة (silent chrome) — قيم افتراضية مبنية تُستخدم عند تركها فارغة.
     */
    public const CHROME_DEFAULTS = [
        'email_header' => "الزمخشري ومشاركوه\nبرنامج التدريب القانوني",
        'email_footer' => "هذه رسالة من برنامج المحاكاة التدريبية — يُرجى الرد على هذا البريد مباشرةً من صندوقك.\nالزمخشري ومشاركوه · الرياض",
        'email_subject_prefix' => '',
        'email_signature' => '',
    ];

    public static function all_values(): array
    {
        $stored = static::query()->pluck('value', 'key');
        $result = [];

        foreach (static::DEFAULTS as $key => $default) {
            $raw = $stored[$key] ?? $default;
            $result[$key] = is_int($default) ? (int) $raw : (string) $raw;
        }

        return $result;
    }

    public static function put(array $values): array
    {
        foreach ($values as $key => $value) {
            if (array_key_exists($key, static::DEFAULTS)) {
                static::updateOrCreate(['key' => $key], ['value' => (string) $value]);
            }
        }

        return static::all_values();
    }

    /**
     * القيم الفعّالة لزينة البريد: المخزَّن إن لم يكن فارغاً، وإلا الافتراضي المبني.
     */
    public static function chromeValues(): array
    {
        $stored = static::query()->pluck('value', 'key');
        $result = [];

        foreach (static::CHROME_DEFAULTS as $key => $default) {
            $raw = $stored[$key] ?? '';
            $result[$key] = trim((string) $raw) === '' ? $default : (string) $raw;
        }

        return $result;
    }

    public static function putChrome(array $values): array
    {
        foreach ($values as $key => $value) {
            if (array_key_exists($key, static::CHROME_DEFAULTS)) {
                static::updateOrCreate(['key' => $key], ['value' => (string) ($value ?? '')]);
            }
        }

        return static::chromeValues();
    }
}
