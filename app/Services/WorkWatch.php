<?php

namespace App\Services;

use App\HelpRequest;
use App\ProductionJob;
use App\ProductionMachine;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Alerts to the managers, checked every five minutes: idle in the system, free too long, a job taking much
 * longer than usual, due dates that will be missed, urgent jobs, help not answered, machines due for service,
 * timers running with nobody there, and things that look wrong. Each alert is sent once.
 */
class WorkWatch
{
    private int $businessId;

    private array $settings;

    public function __construct(int $businessId)
    {
        $this->businessId = $businessId;
        $this->settings = ProductionFlow::settings();
    }

    public static function ready(): bool
    {
        return Schema::hasTable('work_alerts');
    }

    public function run(): void
    {
        $hour = (int) now()->format('G');
        $alerts = [];
        $live = null;
        if ($hour >= 7 && $hour < 21) {
            $live = (new ProductionPerformance($this->businessId))->live();
            $alerts = array_merge($alerts, $this->people($live['rows']), $this->slowJobs(), $this->help());
        }
        if ($hour >= 8 && $hour < 19) {
            $alerts = array_merge($alerts, $this->dueDates(), $this->machines());
        }
        foreach ((new WorkLeftovers($this->businessId))->quietTimers((int) $this->settings['alert_quiet']) as $row) {
            $alerts[] = ['quiet', $row['user_id'], $row['ref'], $row['text']];
        }
        if (SensitiveActions::ready()) {
            foreach ((new SensitiveActions())->suspicious($this->businessId, now()->toDateString(), now()->toDateString()) as [$day, $userId, $kind, $text, $ref]) {
                $alerts[] = ['watch', $userId, 'watch-'.$ref, '🔎 *'.($userId ? EmployeeTodoNotifier::name($userId) : 'Somebody').'*: '.$text];
            }
        }
        $this->send($alerts);

        if (! empty($this->settings['weekly_report']) && now()->isMonday() && $hour >= 8 && $hour < 12 && Cache::add('owner_week_'.now()->toDateString(), 1, 86400 * 2)) {
            $text = (new OwnerReports($this->businessId))->weekMessage();
            if ($text) {
                app(ProductionNotifier::class)->tellManagers($text);
            }
        }
        if ($hour >= 9 && $hour < 18 && Cache::add('customer_delays_'.now()->format('Y-m-d-H'), 1, 3600)) {
            (new CustomerTracking())->sendDelays();
        }
    }

    /** Idle with the system open, free too long. */
    private function people(array $rows): array
    {
        $out = [];
        $idle = (int) $this->settings['alert_idle'];
        $free = (int) $this->settings['alert_free'];
        foreach ($rows as $id => $row) {
            if ($free > 0 && $row['state'] === 'free' && $row['minutes'] >= $free) {
                $out[] = ['free', $id, 'free-'.$id.'-'.$row['since'], '🟠 *'.$row['name'].'* has been free for '.\App\ProductionJobStage::duration($row['minutes'])
                    .($row['waiting_todos'] ? ', with '.$row['waiting_todos'].' to-dos waiting' : '').'.'];
            }
            $system = $row['system'] ?? null;
            if ($idle > 0 && $system && $system['state'] === 'idle' && $system['input'] && in_array($row['state'], ['free', 'system'], true)) {
                $minutes = intdiv(now()->getTimestamp() - $system['input'], 60);
                if ($minutes >= $idle) {
                    $out[] = ['idle', $id, 'idle-'.$id.'-'.$system['input'], '💤 *'.$row['name'].'*: '.$system['page'].' is open, but nothing was done for '.\App\ProductionJobStage::duration($minutes).'.'];
                }
            }
        }

        return $out;
    }

    /** Section work taking longer than usual by the set percent. */
    private function slowJobs(): array
    {
        $over = (int) $this->settings['alert_over'];
        if ($over <= 0) {
            return [];
        }
        $out = [];
        foreach ((new WorkPlanner($this->businessId))->openJobs() as $row) {
            if ($row['expected'] && $row['running'] && $row['worked'] >= $row['expected'] * (1 + $over / 100) && $row['worked'] - $row['expected'] >= 15) {
                $names = implode(', ', array_map(fn ($id) => EmployeeTodoNotifier::name($id), $row['running']));
                $out[] = ['slow', $row['running'][0], 'slow-'.$row['job']->id.'-'.$row['stage'], '🐢 *'.$row['job']->job_number.' '.$row['job']->title.'* ('.$row['stage_label'].'): '
                    .\App\ProductionJobStage::duration($row['worked']).' so far, usually '.\App\ProductionJobStage::duration($row['expected']).' ('.$row['basis'].'). On it: '.$names.'.'];
            }
        }

        return $out;
    }

    /** Jobs that will miss the due date, and urgent jobs nobody works on. */
    private function dueDates(): array
    {
        $out = [];
        $planner = new WorkPlanner($this->businessId);
        if (! empty($this->settings['alert_deadline'])) {
            foreach ($planner->atRisk() as $row) {
                $out[] = ['deadline', null, 'risk-'.$row['job']->id.'-'.now()->toDateString(), '⏰ *'.$row['job']->job_number.' '.$row['job']->title.'*, '.$row['stage_label'].', due '
                    .date('d M', strtotime($row['due'])).': '.$row['why'].'.', $row['job']];
            }
        }
        if (! empty($this->settings['alert_urgent'])) {
            foreach ($planner->openJobs() as $row) {
                $waiting = $row['job']->updated_at ? intdiv(now()->getTimestamp() - $row['job']->updated_at->getTimestamp(), 60) : 0;
                if ($row['job']->priority === 'urgent' && ! $row['running'] && ! $row['hold'] && $waiting >= 60) {
                    $out[] = ['urgent', null, 'urgent-'.$row['job']->id.'-'.now()->format('Y-m-d-H'), '🔥 *Urgent* '.$row['job']->job_number.' '.$row['job']->title.' in '.$row['stage_label']
                        .': nobody is working on it'.($row['people'] ? ' (given to '.implode(', ', array_map(fn ($id) => EmployeeTodoNotifier::name($id), $row['people'])).')' : ', nobody named').'.', $row['job']];
                }
            }
        }

        return $out;
    }

    /** Help asked and not answered. */
    private function help(): array
    {
        $minutes = (int) $this->settings['alert_help'];
        if ($minutes <= 0 || ! Schema::hasTable('help_requests')) {
            return [];
        }
        $out = [];
        foreach (HelpRequest::where('business_id', $this->businessId)->where('status', 'open')->where('created_at', '<=', now()->subMinutes($minutes))->get() as $request) {
            $out[] = ['help', (int) $request->user_id, 'help-late-'.$request->id, '❗ *'.HelpRequest::KINDS[$request->kind].'* from '.EmployeeTodoNotifier::name((int) $request->user_id)
                .' is still not answered after '.\App\ProductionJobStage::duration($request->created_at->diffInMinutes(now())).'.'];
        }

        return $out;
    }

    /** Machines due for service, and machines down for more than a day. */
    private function machines(): array
    {
        if (! Schema::hasTable('production_machines')) {
            return [];
        }
        $out = [];
        foreach (ProductionMachine::with('openDown')->where('business_id', $this->businessId)->where('active', 1)->get() as $machine) {
            $next = $machine->nextService();
            if ($next && $next <= now()->toDateString() && ! $machine->openDown) {
                $out[] = ['service', null, 'service-'.$machine->id.'-'.$next, '🔧 *'.$machine->name.'* is due for service ('.date('d M', strtotime($next)).').'];
            }
            if ($machine->openDown && $machine->openDown->started_at->lt(now()->subDay())) {
                $out[] = ['down', null, 'down-'.$machine->openDown->id.'-'.now()->toDateString(), '🛠 *'.$machine->name.'* has been down since '.$machine->openDown->started_at->format('d M, h:i A').'.'];
            }
        }

        return $out;
    }

    /** Sends each alert once: one message to the managers with all new alerts. */
    private function send(array $alerts): void
    {
        $new = [];
        foreach ($alerts as $alert) {
            [$kind, $userId, $ref, $text] = $alert;
            $ref = mb_substr($ref, 0, 120);
            if (DB::table('work_alerts')->where('ref', $ref)->exists()) {
                continue;
            }
            DB::table('work_alerts')->insert(['business_id' => $this->businessId, 'user_id' => $userId, 'kind' => $kind, 'ref' => $ref, 'text' => mb_substr($text, 0, 500), 'sent_at' => now()]);
            $new[] = $text;
        }
        if ($new) {
            app(ProductionNotifier::class)->tellManagers(implode("\n\n", array_merge(array_slice($new, 0, 12), count($new) > 12 ? ['and '.(count($new) - 12).' more'] : [], [route('production.performance', ['tab' => 'alerts'])])));
        }
    }

    /** Alerts sent lately, for the Alerts tab. */
    public static function recent(int $businessId, int $days = 7)
    {
        return DB::table('work_alerts')->where('business_id', $businessId)->where('sent_at', '>=', now()->subDays($days)->toDateTimeString())->orderByDesc('sent_at')->limit(300)->get();
    }

    public static function prune(): void
    {
        if (self::ready()) {
            DB::table('work_alerts')->where('sent_at', '<', now()->subDays(90)->toDateTimeString())->delete();
        }
    }
}
