<?php

namespace Modules\Accounting\Services\Posting;

/**
 * Collects transactions/payments changed during a request and posts them once,
 * after the response (app terminating). By then all of the request's database
 * work is committed or rolled back, and AutoPostingService reads the final
 * state, so a sale saved several times in one request is posted once.
 */
class PostingQueue
{
    private $transactions = [];
    private $payments = [];
    private $flushing = false;

    public function transaction($id): void
    {
        if (! empty($id)) {
            $this->transactions[(int) $id] = true;
        }
    }

    public function payment($id): void
    {
        if (! empty($id)) {
            $this->payments[(int) $id] = true;
        }
    }

    public function isEmpty(): bool
    {
        return empty($this->transactions) && empty($this->payments);
    }

    public function flush(): void
    {
        if ($this->flushing || $this->isEmpty()) {
            return;
        }
        $this->flushing = true;

        try {
            $service = app(AutoPostingService::class);

            $transactions = array_keys($this->transactions);
            $payments = array_keys($this->payments);
            $this->transactions = [];
            $this->payments = [];

            foreach ($transactions as $id) {
                try {
                    // Also re-posts this transaction's payments.
                    $service->syncTransaction($id);
                } catch (\Throwable $e) {
                    report($e);
                }
            }

            foreach ($payments as $id) {
                try {
                    $service->syncPayment($id);
                } catch (\Throwable $e) {
                    report($e);
                }
            }
        } finally {
            $this->flushing = false;
        }
    }
}
