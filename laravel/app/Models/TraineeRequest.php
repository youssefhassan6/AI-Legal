<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TraineeRequest extends Model
{
    public const PENDING = 'pending';
    public const APPROVED = 'approved';
    public const REJECTED = 'rejected';

    protected $fillable = ['email', 'status', 'ip_address', 'reviewed_at'];

    protected $casts = ['reviewed_at' => 'datetime'];

    public function scopePending($query)
    {
        return $query->where('status', self::PENDING);
    }
}
