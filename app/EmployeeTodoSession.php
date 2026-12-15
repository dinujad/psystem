<?php

namespace App;

use Illuminate\Database\Eloquent\Model;

/** One person working on one to-do, from Start or Continue until Pause or End. */
class EmployeeTodoSession extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected $casts = ['started_at' => 'datetime', 'ended_at' => 'datetime', 'auto_ended' => 'boolean'];
}
