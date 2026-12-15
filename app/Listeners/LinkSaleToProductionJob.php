<?php

namespace App\Listeners;

use App\Events\SellCreatedOrModified;
use App\Services\ProductionFlow;

/** A new invoice finds the production job of the same customer. Never stops the sale. */
class LinkSaleToProductionJob
{
    public function handle(SellCreatedOrModified $event)
    {
        try {
            app(ProductionFlow::class)->autoLinkSale($event->transaction);
        } catch (\Throwable $e) {
            \Log::warning('Invoice not linked to a production job: '.$e->getMessage());
        }
    }
}
