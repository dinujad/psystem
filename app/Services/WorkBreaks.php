<?php

namespace App\Services;

use App\EmployeeTodoSession;
use App\EmployeeWeeklyPlanItem;
use App\ProductionJob;
use App\ProductionWorkSession;
use App\WorkBreak;
use Illuminate\Support\Facades\DB;

/** Tea, lunch and other breaks. The timers of the person stop with the break and go on after it. */
class WorkBreaks
{
    public static function current(int $userId): ?WorkBreak
    {
        return WorkBreak::where('user_id', $userId)->whereNull('ended_at')->orderByDesc('id')->first();
    }

    public function start(int $userId, int $businessId, string $kind): WorkBreak
    {
        $open = self::current($userId);
        if ($open && ! self::forgotten($open)) {
            throw new \RuntimeException('You are already on a break.');
        }

        return DB::transaction(function () use ($userId, $businessId, $kind) {
            $this->finish($userId, false);
            $paused = ['jobs' => [], 'todos' => []];
            foreach (ProductionWorkSession::where('user_id', $userId)->whereNull('ended_at')->get() as $session) {
                ProductionFlow::closeTimer($session);
                if (! $session->auto_ended) {
                    $paused['jobs'][] = (int) $session->job_id;
                }
            }
            foreach (EmployeeTodoSession::where('user_id', $userId)->whereNull('ended_at')->get() as $session) {
                ProductionFlow::closeTimer($session);
                EmployeeWeeklyPlanItem::where('id', $session->item_id)->where('is_completed', 0)->update(['status' => 'paused']);
                if (! $session->auto_ended) {
                    $paused['todos'][] = (int) $session->item_id;
                }
            }

            return WorkBreak::create(['business_id' => $businessId, 'user_id' => $userId, 'kind' => $kind, 'started_at' => now(), 'paused' => $paused]);
        });
    }

    /** Ends the break. With $goOn the timers that ran before it start again. Returns what goes on. */
    public function finish(int $userId, bool $goOn): array
    {
        $break = self::current($userId);
        if (! $break) {
            return [];
        }
        $forgotten = self::forgotten($break);
        ProductionFlow::closeTimer($break);
        if (! $goOn || $forgotten) {
            return [];
        }

        $names = [];
        $paused = $break->paused ?: [];
        foreach ($paused['jobs'] ?? [] as $id) {
            $job = ProductionJob::find($id);
            try {
                if ($job && app(ProductionFlow::class)->mayGoOn($job, $userId)) {
                    app(ProductionFlow::class)->startWork($job, $userId);
                    $names[] = $job->job_number;
                }
            } catch (\PDOException $e) {
                throw $e;
            } catch (\RuntimeException $e) {
                // Moved, finished or put on hold during the break.
            }
        }
        foreach ($paused['todos'] ?? [] as $id) {
            $item = EmployeeWeeklyPlanItem::find($id);
            if ($item && ! $item->is_completed && $item->plan && (int) $item->plan->employee_id === $userId
                && ! empty(app(EmployeeTodoPerformance::class)->start($item)['success'])) {
                $names[] = $item->title;
            }
        }

        return $names;
    }

    /** Somebody who starts to work is not on a break any more. */
    public static function backToWork(int $userId): void
    {
        $break = self::current($userId);
        if ($break) {
            ProductionFlow::closeTimer($break);
        }
    }

    private static function forgotten(WorkBreak $break): bool
    {
        return $break->started_at->toDateString() !== now()->toDateString();
    }
}
