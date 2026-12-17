<?php

namespace App;

use Illuminate\Database\Eloquent\Model;

/** A time a machine could not be used: broken or in service. */
class ProductionMachineDown extends Model
{
    public const KINDS = ['broken' => 'Broken', 'service' => 'Service'];

    protected $guarded = ['id'];

    protected $casts = ['started_at' => 'datetime', 'ended_at' => 'datetime', 'cost' => 'float'];

    public function machine()
    {
        return $this->belongsTo(ProductionMachine::class, 'machine_id');
    }

    public function reporter()
    {
        return $this->belongsTo(User::class, 'by');
    }

    public function minutes(?int $from = null, ?int $to = null): int
    {
        $s = $this->started_at->getTimestamp();
        $e = $this->ended_at ? $this->ended_at->getTimestamp() : now()->getTimestamp();
        $s = $from ? max($s, $from) : $s;
        $e = $to ? min($e, $to) : $e;

        return max(0, intdiv($e - $s, 60));
    }
}
