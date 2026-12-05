<?php

namespace Modules\Accounting\Http\Controllers;

use Illuminate\Routing\Controller;
use Modules\Accounting\Services\LedgerRepairService;
use Modules\Accounting\Utils\TransactionAccountMap;

class LedgerHealthController extends Controller
{
    private $repair;

    public function __construct(LedgerRepairService $repair)
    {
        $this->repair = $repair;
    }

    public function index()
    {
        $this->authorizeManage();

        $businessId = (int) session('business.id');
        $health = $this->repair->check($businessId);
        $map = new TransactionAccountMap();
        $mapped = [
            'Sales' => $map->linkedAccount($businessId, 'sale')['name'],
            'Purchases' => $map->linkedAccount($businessId, 'purchase')['name'],
            'Expenses' => $map->linkedAccount($businessId, 'expense')['name'],
        ];

        return view('accounting::settings.ledger_health', compact('health', 'mapped'));
    }

    public function repair()
    {
        $this->authorizeManage();
        @set_time_limit(0);

        $businessId = (int) session('business.id');
        try {
            $result = $this->repair->repair($businessId);
        } catch (\Throwable $e) {
            report($e);
            session()->flash('status', ['success' => 0, 'msg' => 'Repair stopped: '.$e->getMessage()]);

            return redirect('accounting/settings/ledger_health');
        }

        $after = $this->repair->check($businessId);
        session()->flash('repair_result', $result);
        session()->flash('status', [
            'success' => 1,
            'msg' => $after['healthy'] ? 'Ledger repaired — debits and credits now balance.' : 'Repair finished. See the remaining items below.',
        ]);

        return redirect('accounting/settings/ledger_health');
    }

    private function authorizeManage(): void
    {
        if (! auth()->user()->can('accounting.manage_accounts')) {
            abort(403, 'Unauthorized action.');
        }
    }
}
