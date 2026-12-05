<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Attempt extends Model
{
    protected $fillable = [
        'trainee_id', 'simulation_id', 'mission_id', 'subject', 'body', 'score',
        'status', 'competencies', 'feedback', 'next_action',
        'injection_flagged',
    ];

    protected $attributes = ['simulation_id' => 'builtin'];

    protected $casts = [
        'competencies' => 'array',
        'feedback' => 'array',
        'injection_flagged' => 'boolean',
    ];

    public function trainee(): BelongsTo
    {
        return $this->belongsTo(Trainee::class);
    }
}
