<?php

namespace App;

use Illuminate\Database\Eloquent\Model;

/** A job sent back to an earlier section. */
class ProductionRework extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['loss_amount' => 'float'];

    public function job()
    {
        return $this->belongsTo(ProductionJob::class, 'job_id');
    }

    public function faultUser()
    {
        return $this->belongsTo(User::class, 'fault_user_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
