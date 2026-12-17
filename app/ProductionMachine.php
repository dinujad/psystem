<?php

namespace App;

use Illuminate\Database\Eloquent\Model;

/** A machine of the workshop, with its service interval and the times it was down. */
class ProductionMachine extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['last_service' => 'date', 'active' => 'boolean'];

    public function downs()
    {
        return $this->hasMany(ProductionMachineDown::class, 'machine_id')->orderByDesc('started_at');
    }

    public function openDown()
    {
        return $this->hasOne(ProductionMachineDown::class, 'machine_id')->whereNull('ended_at')->latest('started_at');
    }

    /** Date of the next service, or null when no interval is set. */
    public function nextService(): ?string
    {
        if (! $this->service_days) {
            return null;
        }

        return ($this->last_service ?: $this->created_at)->copy()->addDays((int) $this->service_days)->toDateString();
    }
}
