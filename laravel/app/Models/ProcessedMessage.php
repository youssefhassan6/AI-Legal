<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProcessedMessage extends Model
{
    protected $primaryKey = 'message_id';
    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = ['message_id'];
}
