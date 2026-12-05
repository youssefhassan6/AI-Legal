<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Trainee extends Model
{
    protected $fillable = ['email', 'name', 'simulation_id', 'current_mission', 'completed'];

    // افتراضي على مستوى النموذج لا على العمود وحده: القيمة الافتراضية في
    // القاعدة لا تظهر في نسخة الذاكرة بعد create()، فيمرّ null إلى مسار الإرسال
    // ويُطلَب من الـ Agent مسارٌ فيه "//".
    protected $attributes = ['simulation_id' => 'builtin', 'current_mission' => 1];

    protected $casts = ['completed' => 'boolean'];

    public function attempts(): HasMany
    {
        return $this->hasMany(Attempt::class);
    }

    public function outboxEmails(): HasMany
    {
        return $this->hasMany(OutboxEmail::class);
    }

    public function passedCount(): int
    {
        return $this->attempts()
            ->where('status', '!=', 'poor')
            ->distinct('mission_id')
            ->count('mission_id');
    }
}
