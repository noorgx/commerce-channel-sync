<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Read-only view of Laravel's failed_jobs table for the dead-letter screen. */
class FailedJob extends Model
{
    public $timestamps = false;

    protected $casts = ['failed_at' => 'datetime'];
}
