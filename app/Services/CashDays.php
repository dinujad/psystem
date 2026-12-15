<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * The cashbook day: start (count the cash), work, end (count again and compare).
 *
 *  Cash accounts   opening is counted by hand; should be = opening + in - out.
 *  Bank accounts   opening and closing come from the system; checking the real balance is optional.
 *
 * Each day stands on its own count, so a difference shows on the day it happened and is not
 * repeated on later days. In and out are saved when the day is closed; if something is added,
 * changed or deleted for that day afterwards, the saved and current figures differ and the day
 * is reported as changed.
 */
class CashDays
{
    private $businessId;
    private $book;

    public function __construct(int $businessId, CashBook $book)
    {
        $this->businessId = $businessId;
        $this->book = $book;
    }

    /** Open payment accounts, cash first. */
    public function accounts(): array
    {
        $accounts = DB::select('SELECT id, name, CASE WHEN is_cash_in_hand = 1 OR is_petty_cash = 1 THEN 1 ELSE 0 END AS is_cash
            FROM accounts WHERE business_id = ? AND is_closed = 0 AND deleted_at IS NULL ORDER BY is_cash DESC, name', [$this->businessId]);

        return array_column($accounts, null, 'id');
    }

    public function find(string $date): ?object
    {
        return $this->first('date = ?', [$date]);
    }

    /** The day that was started and not ended yet. */
    public function openDay(): ?object
    {
        return $this->first("status = 'open'", []);
    }

    public function latest(string $before = '9999-12-31'): ?object
    {
        return $this->first('date < ?', [$before]);
    }

    public function isClosed(string $date): bool
    {
        $day = $this->find($date);

        return $day && $day->status === 'closed';
    }

    /** Why this date cannot be started, or null when it can. */
    public function cannotStart(string $date): ?string
    {
        if ($date > date('Y-m-d')) {
            return 'This day has not come yet.';
        }
        if ($open = $this->openDay()) {
            return 'End '.date('d M Y', strtotime($open->date)).' first. It is still open.';
        }
        $latest = $this->latest();
        if ($latest && $latest->date >= $date) {
            return 'Days are started in order. The last one is '.date('d M Y', strtotime($latest->date)).'.';
        }

        return null;
    }

    /**
     * One line per account for this date.
     *
     * @return array account id => line
     */
    public function lines(string $date, ?object $day, ?array $moves = null): array
    {
        $moves = $moves ?? ($this->book->movements($date, $date)[$date] ?? []);
        $saved = $day ? $this->savedLines([$day->id])[$day->id] ?? [] : [];

        if ($day && $day->status === 'closed') {
            $lines = [];
            foreach ($saved as $line) {
                $now = $moves[$line->account_id] ?? null;
                $line->in = (float) $line->money_in;
                $line->out = (float) $line->money_out;
                $line->expected = (float) $line->closing_expected;
                $line->changed = round(($now->in ?? 0) - ($now->out ?? 0) - $line->in + $line->out, 2);
                $line->moved = abs(($now->in ?? 0) - $line->in) > 0.005 || abs(($now->out ?? 0) - $line->out) > 0.005;
                $lines[$line->account_id] = $this->finish($line);
            }

            return $lines;
        }

        $before = $this->book->balances($date);
        $carried = $this->carried($date, $before);
        $lines = [];
        foreach ($this->accounts() as $id => $account) {
            $line = $saved[$id] ?? (object) ['account_id' => (int) $id, 'opening_expected' => null, 'opening' => null,
                'closing' => null, 'reason' => null, 'notes_count' => null];
            $line->name = $account->name;
            $line->is_cash = (int) $account->is_cash;
            $expected = round($line->is_cash ? $carried[$id] ?? 0 : $before[$id] ?? 0, 2);
            $line->opening_expected = $line->opening_expected ?? $expected;
            // Banks follow the system until the day is closed.
            $line->opening = $line->is_cash && $line->opening !== null ? (float) $line->opening : $expected;
            $line->system = round($before[$id] ?? 0, 2);
            $line->in = round($moves[$id]->in ?? 0, 2);
            $line->out = round($moves[$id]->out ?? 0, 2);
            $line->expected = round($line->opening + $line->in - $line->out, 2);
            $line->closing = null;
            $line->changed = 0.0;
            $line->moved = false;
            $lines[$id] = $this->finish($line);
        }

        return $lines;
    }

    /** Cash, bank and difference totals of a set of lines. */
    public static function totals(array $lines): object
    {
        $total = (object) ['opening' => 0.0, 'in' => 0.0, 'out' => 0.0, 'expected' => 0.0, 'counted' => 0.0,
            'bank' => 0.0, 'short' => 0.0, 'over' => 0.0, 'changed' => 0];
        foreach ($lines as $line) {
            if ($line->is_cash) {
                foreach (['opening', 'in', 'out', 'expected'] as $key) {
                    $total->$key = round($total->$key + $line->$key, 2);
                }
                $total->counted = round($total->counted + (float) $line->closing, 2);
            } else {
                $total->bank = round($total->bank + ($line->closing ?? $line->expected), 2);
            }
            if ($line->diff < 0) {
                $total->short = round($total->short - $line->diff, 2);
            } elseif ($line->diff > 0) {
                $total->over = round($total->over + $line->diff, 2);
            }
            $total->changed += $line->moved ? 1 : 0;
        }

        return $total;
    }

    /**
     * Payments of the day that will make the count wrong: no account, cash put in a bank
     * account, or a card / transfer / online payment put in a cash account.
     */
    public function problems(string $date): array
    {
        $accounts = $this->accounts();
        $problems = [];
        foreach ($this->book->rows('daily', $date, $date) as $row) {
            if ($row->source !== 'payment') {
                continue;
            }
            $isCash = ! empty($accounts[$row->account_id]->is_cash);
            if (! $row->account_id) {
                $row->why = 'No account chosen';
            } elseif ($row->method === 'cash' && ! $isCash) {
                $row->why = 'Cash, but recorded in '.$row->account;
            } elseif ($isCash && in_array($row->method, ['card', 'bank_transfer', 'onepay', 'payzy'], true)) {
                $row->why = 'Not cash, but recorded in '.$row->account;
            } else {
                continue;
            }
            $problems[] = $row;
        }

        return $problems;
    }

    /**
     * Every day in the range that was started, or that had money moving without being started.
     *
     * @return array newest first
     */
    public function report(string $from, string $to): array
    {
        $to = min($to, date('Y-m-d'));
        $moves = $from <= $to ? $this->book->movements($from, $to) : [];
        $days = array_column(DB::select('SELECT * FROM cashbook_days WHERE business_id = ? AND date >= ? AND date <= ?',
            [$this->businessId, $from, $to]), null, 'date');
        $first = DB::select('SELECT MIN(date) AS date FROM cashbook_days WHERE business_id = ?', [$this->businessId])[0]->date;
        $dates = array_filter(array_unique(array_merge(array_keys($moves), array_keys($days))), function ($date) use ($first) {
            return $first && $date >= $first; // days before this was first used are not missing
        });
        rsort($dates);
        $names = $this->people($days);

        $rows = [];
        foreach ($dates as $date) {
            $day = $days[$date] ?? null;
            $lines = $day ? $this->lines($date, $day, $moves[$date] ?? []) : [];
            $row = self::totals($lines);
            $row->date = $date;
            $row->status = $day->status ?? 'missing';
            $row->opened_by = $day ? $names[$day->opened_by] ?? null : null;
            $row->opened_at = $day->opened_at ?? null;
            $row->closed_by = $day && $day->closed_by ? $names[$day->closed_by] ?? null : null;
            $row->closed_at = $day->closed_at ?? null;
            $row->reopened = $day ? count(json_decode((string) $day->history, true) ?: []) : 0;
            $none = $moves[$date][0] ?? null;
            $row->no_account = $none ? round($none->in + $none->out, 2) : 0.0;
            $row->reasons = array_values(array_filter(array_map(function ($line) {
                return $line->diff ? trim($line->name.': '.$line->reason) : null;
            }, $lines)));
            $row->ok = $row->status === 'closed' && ! $row->short && ! $row->over && ! $row->changed && ! $row->no_account;
            $rows[] = $row;
        }

        return $rows;
    }

    /** User names for opened_by, closed_by and reopened by. */
    public function people(array $days): array
    {
        $ids = [];
        foreach ($days as $day) {
            array_push($ids, (int) $day->opened_by, (int) $day->closed_by);
            foreach (json_decode((string) $day->history, true) ?: [] as $event) {
                $ids[] = (int) $event['by'];
            }
        }

        return $this->book->staffNames($ids);
    }

    /**
     * Cash that should be in hand at the start of this date: what was counted at the last close,
     * plus anything recorded on days in between. Accounts never counted use the system balance.
     */
    private function carried(string $date, array $balances): array
    {
        $last = $this->first("status = 'closed' AND date < ?", [$date]);
        if (! $last) {
            return $balances;
        }
        $result = $balances;
        $between = $this->book->movements(date('Y-m-d', strtotime($last->date.' +1 day')), date('Y-m-d', strtotime($date.' -1 day')));
        foreach ($this->savedLines([$last->id])[$last->id] ?? [] as $id => $line) {
            if (! $line->is_cash || $line->closing === null) {
                continue;
            }
            $result[$id] = (float) $line->closing;
            foreach ($between as $moves) {
                $result[$id] += ($moves[$id]->in ?? 0) - ($moves[$id]->out ?? 0);
            }
        }

        return $result;
    }

    private function finish(object $line): object
    {
        foreach (['opening_expected', 'opening', 'closing'] as $key) {
            $line->$key = $line->$key === null ? null : round((float) $line->$key, 2);
        }
        $line->diff = $line->closing === null ? 0.0 : round($line->closing - $line->expected, 2);

        return $line;
    }

    private function savedLines(array $dayIds): array
    {
        $result = [];
        foreach (DB::select('SELECT * FROM cashbook_day_lines WHERE day_id IN ('.implode(',', array_map('intval', $dayIds)).')
            ORDER BY is_cash DESC, name') as $line) {
            $result[$line->day_id][$line->account_id] = $line;
        }

        return $result;
    }

    private function first(string $where, array $bind): ?object
    {
        return DB::select('SELECT * FROM cashbook_days WHERE business_id = ? AND '.$where.' ORDER BY date DESC LIMIT 1',
            array_merge([$this->businessId], $bind))[0] ?? null;
    }
}
