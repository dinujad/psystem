<?php

namespace App;

use Illuminate\Database\Eloquent\Model;

/** One thing to make in a job, such as "Banner 6x4" x 5. */
class ProductionJobItem extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['quantity' => 'float'];

    public function label(): string
    {
        return $this->name.' × '.(float) $this->quantity;
    }
}
