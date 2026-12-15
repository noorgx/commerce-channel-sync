<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Read-only view of Laravel's failed_jobs table for the dead-letter screen. */
/**
 * @property string $uuid
 * @property string $queue
 * @property string $payload
 * @property string $exception
 */
class FailedJob extends Model
{
    public $timestamps = false;

    protected $casts = ['failed_at' => 'datetime'];
}
