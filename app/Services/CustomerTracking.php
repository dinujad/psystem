<?php

namespace App\Services;

use App\ProductionJob;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/** The customer's own link to see where the job is, and the message when it is late. */
class CustomerTracking
{
    public static function ready(): bool
    {
        static $ready = null;

        return $ready ?? ($ready = Schema::hasColumn('production_jobs', 'track_token'));
    }

    /** The tracking link of a job, made the first time it is needed. Null when the link is switched off. */
    public static function link(ProductionJob $job): ?string
    {
        if (! self::ready() || empty(ProductionFlow::settings()['track_link'])) {
            return null;
        }
        if (! $job->track_token) {
            $job->forceFill(['track_token' => Str::random(32)])->saveQuietly();
        }

        return route('track', $job->track_token);
    }

    /** What the customer sees: the steps, where the job is now, and the due date. Nothing about staff or money. */
    public static function view(ProductionJob $job): array
    {
        $labels = ProductionJob::allStages();
        $route = $job->routeStages();
        $here = array_search($job->current_stage, $route, true);
        $steps = [];
        foreach ($route as $i => $stage) {
            $steps[] = ['label' => $stage === 'completed' ? 'Ready' : ($labels[$stage] ?? ucfirst($stage)), 'state' => $here === false ? 'next' : ($i < $here ? 'done' : ($i === $here ? 'now' : 'next'))];
        }
        $status = $job->status === 'cancelled' ? 'Cancelled'
            : ($job->current_stage === 'completed' ? ($job->customer_out_at ? 'Handed over' : 'Ready') : ($job->status === 'hold' ? 'Waiting' : 'In progress'));
        $waiting = $job->status === 'hold' ? (['design_approval' => 'Waiting for your approval of the design', 'advance' => 'Waiting for the advance payment', 'customer' => 'Waiting for details from you'][$job->hold_reason] ?? 'Waiting, we will contact you') : null;

        return [
            'number' => $job->job_number, 'title' => $job->title, 'customer' => $job->customer_name, 'steps' => $steps, 'status' => $status, 'waiting' => $waiting,
            'due' => $job->due_date ? $job->due_date->format('D, d M Y') : null,
            'late' => $job->isOpen() && $job->current_stage !== 'completed' && $job->due_date && $job->due_date->toDateString() < now()->toDateString(),
            'items' => $job->items->map(fn ($item) => $item->label())->all(),
            'updated' => $job->updated_at ? $job->updated_at->format('d M, h:i A') : null,
        ];
    }

    /** Open jobs past the due date: the customer is told once, with the link. */
    public function sendDelays(): int
    {
        if (! self::ready() || empty(ProductionFlow::settings()['notify_delay'])) {
            return 0;
        }
        $sent = 0;
        $jobs = ProductionJob::where('current_stage', '!=', 'completed')->where('status', 'active')->whereNotNull('due_date')
            ->where('due_date', '<', now()->toDateString())->whereNull('delay_sent_at')->whereNotNull('customer_phone')->where('customer_phone', '!=', '')
            ->where('due_date', '>=', now()->subDays(7)->toDateString())->limit(30)->get();
        foreach ($jobs as $job) {
            $job->forceFill(['delay_sent_at' => now()])->saveQuietly();
            $result = app(ProductionNotifier::class)->notifyCustomerDelay($job, self::link($job));
            $sent += ! empty($result['success']) ? 1 : 0;
            if (! empty($result['success'])) {
                app(ProductionFlow::class)->log($job, 'The customer was told the job is late.', null);
            }
        }

        return $sent;
    }
}
