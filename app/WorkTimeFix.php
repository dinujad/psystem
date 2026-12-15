<?php

namespace App;

use Illuminate\Database\Eloquent\Model;

/** A wrong timer corrected by the manager. */
class WorkTimeFix extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['old_start' => 'datetime', 'old_end' => 'datetime', 'new_start' => 'datetime', 'new_end' => 'datetime'];

    public function fixer()
    {
        return $this->belongsTo(User::class, 'fixed_by');
    }
}
