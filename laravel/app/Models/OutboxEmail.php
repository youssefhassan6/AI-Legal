<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OutboxEmail extends Model
{
    protected $fillable = [
        'trainee_id', 'simulation_id', 'mission_id', 'kind', 'to_email', 'from_name', 'from_email',
        'subject', 'body', 'attachments', 'send_after', 'sent_at', 'delivery',
    ];

    protected $attributes = ['simulation_id' => 'builtin'];

    protected $casts = [
        'attachments' => 'array',
        'send_after' => 'datetime',
        'sent_at' => 'datetime',
    ];

    public function trainee(): BelongsTo
    {
        return $this->belongsTo(Trainee::class);
    }

    public function scopeDue(Builder $query): Builder
    {
        return $query->whereNull('sent_at')->where('send_after', '<=', now());
    }
}
