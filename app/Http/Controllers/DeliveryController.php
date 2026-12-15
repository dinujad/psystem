<?php

namespace App\Http\Controllers;

use App\Contact;
use App\DeliveryParcel;
use App\Events\SellCreatedOrModified;
use App\ProductionJob;
use App\ProductionStageEmployee;
use App\Services\DeliverySettings;
use App\Services\DeliveryTrackingNotifier;
use App\Services\FardarDeliveryService;
use App\Services\FardarRates;
use App\Transaction;
use App\Utils\TransactionUtil;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

class DeliveryController extends Controller
{
    public function __construct(protected FardarDeliveryService $fardar)
    {
    }

    protected function checkAccess(): void
    {
        if (
            auth()->user()->can('access_shipping')
            || auth()->user()->can('access_own_shipping')
            || auth()->user()->can('sell.view')
            || auth()->user()->can('send_notifications')
            || ProductionStageEmployee::where('stage', 'dispatch')->where('user_id', auth()->id())->exists()
        ) {
            return;
        }

        abort(403, 'Unauthorized.');
    }

    public function index(Request $request)
    {
        $this->checkAccess();

        $businessId = (int) session('user.business_id');
        $search = trim((string) $request->get('q', ''));
        $states = ['pending', 'transit', 'delivered', 'failed'];
        $status = in_array($request->get('status'), $states, true) ? $request->get('status') : 'all';

        $parcels = DeliveryParcel::with('transaction')
            ->where('business_id', $businessId)
            ->when($status !== 'all', function ($q) use ($status) {
                $q->where('state', $status);
            })
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($q) use ($search) {
                    foreach (['waybill_no', 'order_id', 'recipient_name', 'recipient_contact_1', 'recipient_city'] as $column) {
                        $q->orWhere($column, 'like', "%{$search}%");
                    }
                    $q->orWhereHas('transaction', function ($t) use ($search) {
                        $t->where('invoice_no', 'like', "%{$search}%");
                    });
                });
            })
            ->orderByDesc('id')
            ->paginate(25)
            ->appends($request->query());

        $counts = DeliveryParcel::where('business_id', $businessId)
            ->groupBy('state')->selectRaw('state, COUNT(*) as total')->pluck('total', 'state')->all();
        $counts['all'] = array_sum($counts);

        // To check against Fardar's monthly bill.
        $month = DeliveryParcel::where('business_id', $businessId)
            ->where('api_status_code', 200)
            ->where('created_at', '>=', now()->startOfMonth())
            ->selectRaw('COUNT(*) as parcels, COALESCE(SUM(COALESCE(courier_fee, 0) + COALESCE(cod_commission, 0)), 0) as cost')
            ->first();

        return view('delivery.index', [
            'parcels' => $parcels,
            'search' => $search,
            'status' => $status,
            'counts' => $counts,
            'month' => $month,
            'fardarConfigured' => $this->fardar->isConfigured(),
        ]);
    }

    public function create(Request $request)
    {
        $this->checkAccess();

        $businessId = (int) session('user.business_id');
        $settings = DeliverySettings::get($businessId);
        $transaction = null;
        $retry = null;
        $form = [
            'waybill_mode' => 'new', 'waybill_id' => '', 'order_id' => '', 'brand' => 'printworks',
            'weight' => '1', 'length' => '', 'width' => '', 'height' => '',
            'parcel_description' => '', 'recipient_name' => '', 'recipient_contact_1' => '', 'recipient_contact_2' => '',
            'recipient_address' => '', 'recipient_city' => '', 'zone' => '',
            'charge_payer' => 'customer', 'exchange' => '0',
        ];
        $transactionId = $request->get('transaction_id');

        // A parcel Fardar refused: open it again with the same details.
        if ($request->filled('retry')) {
            $retry = DeliveryParcel::where('business_id', $businessId)->findOrFail($request->get('retry'));
            if ($retry->isSynced()) {
                return redirect()->route('delivery.show', $retry->id);
            }
            $transactionId = $retry->transaction_id;
        }

        // Opened from a production job: its invoice, or its customer when it has none.
        $jobId = $retry ? $retry->production_job_id : $request->get('job_id');
        $job = $jobId ? ProductionJob::with(['sale', 'parent.sale', 'items'])->findOrFail($jobId) : null;
        if ($job && ! $retry && ($sale = $job->invoice())) {
            $transactionId = $sale->id;
        }

        if ($transactionId) {
            $transaction = $this->findSale($businessId, $transactionId);
            $contact = $transaction->contact;
            $form['order_id'] = preg_replace('/\D+/', '', (string) $transaction->invoice_no) ?: (string) $transaction->id;
            $form['brand'] = DeliverySettings::brand($transaction->document_brand);
            $form['parcel_description'] = 'Invoice '.($transaction->invoice_no ?: $transaction->id);
            $form['recipient_address'] = $this->buildAddress($contact, $transaction);
            if ($contact) {
                $form['recipient_name'] = $contact->name ?: $contact->supplier_business_name;
                $form['recipient_contact_1'] = $contact->mobile ?: $contact->landline;
                $form['recipient_contact_2'] = $contact->alternate_number;
                $form['recipient_city'] = DeliverySettings::cityName($settings, (string) $contact->city) ?? $contact->city;
            }
            if (! empty($transaction->delivered_to)) {
                $form['recipient_name'] = $transaction->delivered_to;
            }
        }

        if ($job) {
            $form['parcel_description'] = mb_substr($job->title.' ('.$job->job_number.')'
                .($job->items->isNotEmpty() ? ': '.$job->items->map(fn ($item) => $item->label())->implode(', ') : ''), 0, 1000);
            $form['recipient_name'] = $form['recipient_name'] ?: $job->customer_name;
            $form['recipient_contact_1'] = $form['recipient_contact_1'] ?: $job->customer_phone;
            $form['order_id'] = $form['order_id'] ?: preg_replace('/\D+/', '', $job->job_number);
        }

        if ($retry) {
            foreach (['waybill_mode', 'order_id', 'parcel_description', 'recipient_name', 'recipient_contact_1', 'recipient_contact_2',
                'recipient_address', 'recipient_city', 'exchange'] as $field) {
                $form[$field] = $retry->{$field};
            }
            $form = array_merge($form, array_filter([
                'waybill_id' => $retry->waybill_no,
                'brand' => $retry->brandKey(),
                'zone' => $retry->zone,
                'weight' => $retry->parcel_weight,
                'length' => $retry->length_cm,
                'width' => $retry->width_cm,
                'height' => $retry->height_cm,
                'charge_payer' => $retry->charge_payer,
            ]));
        }

        $existingParcel = $transaction ? $this->activeParcel($businessId, (int) $transaction->id) : null;

        $recentSales = $transaction ? collect() : Transaction::with('contact')
            ->where('business_id', $businessId)
            ->where('type', 'sell')
            ->where('status', 'final')
            ->whereNotIn('id', DeliveryParcel::where('business_id', $businessId)
                ->where('api_status_code', 200)->whereNotNull('transaction_id')->select('transaction_id'))
            ->orderByDesc('id')
            ->limit(10)
            ->get();

        return view('delivery.create', [
            'form' => $form,
            'settings' => $settings,
            'transaction' => $transaction,
            'job' => $job,
            'balanceDue' => $transaction ? $this->balanceDue($transaction) : 0,
            'invoiceDelivery' => $transaction ? (float) $transaction->shipping_charges : 0,
            'retry' => $retry,
            'recentSales' => $recentSales,
            'existingParcel' => $existingParcel,
            'fardarConfigured' => $this->fardar->isConfigured(),
        ]);
    }

    /** Delivery cost for the form. */
    public function quote(Request $request)
    {
        $this->checkAccess();

        $data = $request->validate([
            'zone' => ['required', Rule::in(array_keys(DeliverySettings::ZONES))],
            'weight' => 'required|numeric|min:0|max:1000',
            'length' => 'nullable|numeric|min:0|max:1000',
            'width' => 'nullable|numeric|min:0|max:1000',
            'height' => 'nullable|numeric|min:0|max:1000',
            'cod' => 'nullable|numeric|min:0',
        ]);

        return response()->json($this->makeQuote((int) session('user.business_id'), $data, (float) ($data['cod'] ?? 0)));
    }

    public function store(Request $request)
    {
        $this->checkAccess();

        $data = $request->validate([
            'waybill_mode' => 'required|in:new,existing',
            'waybill_id' => 'nullable|required_if:waybill_mode,existing|string|max:50',
            'transaction_id' => 'nullable|integer',
            'production_job_id' => 'nullable|integer|exists:production_jobs,id',
            'retry_id' => 'nullable|integer',
            'order_id' => 'nullable|string|max:100',
            'brand' => ['required', Rule::in(array_keys(DeliverySettings::BRANDS))],
            'weight' => 'required|numeric|min:0.01|max:1000',
            'length' => 'nullable|numeric|min:0|max:1000',
            'width' => 'nullable|numeric|min:0|max:1000',
            'height' => 'nullable|numeric|min:0|max:1000',
            'parcel_description' => 'required|string|max:1000',
            'recipient_name' => 'required|string|max:191',
            'recipient_contact_1' => 'required|string|max:30',
            'recipient_contact_2' => 'nullable|string|max:30',
            'recipient_address' => 'required|string|max:2000',
            'recipient_city' => 'required|string|max:100',
            'zone' => ['required', Rule::in(array_keys(DeliverySettings::ZONES))],
            'charge_payer' => 'required|in:customer,us',
            'customer_charge' => 'nullable|numeric|min:0',
            'amount' => 'required|numeric|min:0',
            'exchange' => 'required|in:0,1',
        ], [
            'waybill_id.required_if' => 'Enter the waybill number.',
            'zone.required' => 'Pick the delivery area of the city.',
        ]);

        $businessId = (int) session('user.business_id');
        $transaction = ! empty($data['transaction_id']) ? $this->findSale($businessId, $data['transaction_id']) : null;

        // Stops a double click from making two waybills.
        $lock = 'fardar-send:'.$businessId.':'.($transaction ? $transaction->id : md5($data['recipient_contact_1'].$data['recipient_address']));
        if (! Cache::add($lock, 1, 60)) {
            return back()->withInput()->with('status', ['success' => 0, 'msg' => 'This parcel is already being sent. Check the delivery list.']);
        }

        try {
            return $this->sendParcel($request, $data, $businessId, $transaction);
        } finally {
            Cache::forget($lock);
        }
    }

    private function sendParcel(Request $request, array $data, int $businessId, ?Transaction $transaction)
    {
        if ($transaction && ! $request->boolean('send_again') && ($existing = $this->activeParcel($businessId, (int) $transaction->id))) {
            return back()->withInput()->with('status', [
                'success' => 0,
                'msg' => 'Invoice '.$transaction->invoice_no.' already has waybill '.$existing->waybill_no.'. Tick "Send another parcel" to send one more.',
            ]);
        }

        $cod = round((float) $data['amount'], 2);
        $quote = $this->makeQuote($businessId, $data, $cod);

        $payer = $data['charge_payer'];
        $charge = $payer === 'customer' ? round((float) ($data['customer_charge'] ?? 0), 2) : 0.0;
        if ($transaction && (float) $transaction->shipping_charges > 0) {
            $payer = 'included'; // the invoice already has a delivery charge
            $charge = (float) $transaction->shipping_charges;
        }

        // Fardar rejects letters in order_id.
        $orderId = preg_replace('/\D+/', '', (string) ($data['order_id'] ?? ''));
        $phone1 = $this->localPhone($data['recipient_contact_1']);
        $phone2 = $this->localPhone((string) ($data['recipient_contact_2'] ?? ''));

        // Saved before sending, so a waybill can never be created without a record here.
        $parcel = ! empty($data['retry_id'])
            ? DeliveryParcel::where('business_id', $businessId)->where(function ($q) {
                $q->whereNull('api_status_code')->orWhere('api_status_code', '!=', 200);
            })->findOrFail($data['retry_id'])
            : new DeliveryParcel(['business_id' => $businessId, 'created_by' => auth()->id()]);
        $parcel->fill([
            'transaction_id' => optional($transaction)->id,
            'production_job_id' => $data['production_job_id'] ?? null,
            'order_id' => $orderId !== '' ? $orderId : null,
            'waybill_no' => $data['waybill_mode'] === 'existing' ? $data['waybill_id'] : null,
            'waybill_mode' => $data['waybill_mode'],
            'brand' => $data['brand'],
            'zone' => $data['zone'],
            'parcel_weight' => (string) (float) $data['weight'],
            'length_cm' => $data['length'] ?? null,
            'width_cm' => $data['width'] ?? null,
            'height_cm' => $data['height'] ?? null,
            'billed_weight' => $quote['billed_weight'],
            'courier_fee' => $quote['courier_fee'],
            'cod_commission' => $quote['cod_commission'],
            'charge_payer' => $payer,
            'customer_charge' => $charge,
            'parcel_description' => $data['parcel_description'],
            'recipient_name' => $data['recipient_name'],
            'recipient_contact_1' => $phone1,
            'recipient_contact_2' => $phone2 !== '' ? $phone2 : null,
            'recipient_address' => $data['recipient_address'],
            'recipient_city' => $data['recipient_city'],
            'amount' => $cod,
            'exchange' => (int) $data['exchange'],
            'current_status' => 'Not sent',
            'api_status_code' => null,
            'api_response' => null,
        ])->save();

        $payload = [
            'order_id' => $orderId,
            'parcel_weight' => (string) $quote['billed_weight'],
            'parcel_description' => $data['parcel_description'],
            'recipient_name' => $data['recipient_name'],
            'recipient_contact_1' => $phone1,
            'recipient_contact_2' => $phone2,
            'recipient_address' => $data['recipient_address'],
            'recipient_city' => $data['recipient_city'],
            'amount' => number_format($cod, 2, '.', ''),
            'exchange' => (string) $data['exchange'],
        ];
        $result = $data['waybill_mode'] === 'existing'
            ? $this->fardar->createExistingWaybill($payload + ['waybill_id' => $data['waybill_id']])
            : $this->fardar->createNewWaybill($payload);

        $parcel->api_status_code = $result['status'];
        $parcel->api_response = $result['raw'];
        if (! $result['success']) {
            $parcel->save();
            $message = 'Not sent to Fardar: '.$result['message'].'.';
            if ($result['status'] === null && $this->fardar->isConfigured()) {
                $message .= ' Check the Fardar website before sending again, in case the parcel was created there.';
            }

            return redirect()->route('delivery.show', $parcel->id)->with('status', ['success' => 0, 'msg' => $message]);
        }

        $parcel->waybill_no = $result['waybill_no'] ?: $parcel->waybill_no;
        $parcel->current_status = 'Pending';
        $parcel->last_update_time = now();
        $parcel->pushStatusHistory('Pending');
        $parcel->save();

        $message = 'Sent to Fardar. Waybill: '.$parcel->waybill_no.'.';
        if ($transaction) {
            try {
                $this->updateSaleAfterSend($transaction, $parcel);
                if ($payer === 'customer' && $charge > 0) {
                    $message .= ' Delivery charge Rs. '.number_format($charge, 2).' is added to invoice '.$transaction->invoice_no.'.';
                }
            } catch (\Throwable $e) {
                Log::error('Delivery sale update failed: '.$e->getMessage(), ['parcel_id' => $parcel->id]);
                $message .= ' The invoice could not be updated. Check its delivery charge and shipping status.';
            }
        }

        try {
            DeliverySettings::rememberZone($businessId, $data['recipient_city'], $data['zone']);
            app(DeliveryTrackingNotifier::class)->notifyCreated($parcel->fresh());
        } catch (\Throwable $e) {
            Log::warning('Delivery follow-up failed: '.$e->getMessage(), ['parcel_id' => $parcel->id]);
        }

        return redirect()->route('delivery.show', $parcel->id)
            ->with('swal_popup', ['type' => 'success', 'title' => 'Sent to Fardar', 'text' => $message]);
    }

    /** Shipping status, waybill and, when the customer pays for delivery, the charge on the invoice. */
    private function updateSaleAfterSend(Transaction $transaction, DeliveryParcel $parcel): void
    {
        $chargeAdded = false;

        DB::transaction(function () use ($transaction, $parcel, &$chargeAdded) {
            $sale = Transaction::lockForUpdate()->findOrFail($transaction->id);
            $before = $sale->replicate();

            $line = 'Fardar Waybill: '.$parcel->waybill_no;
            if (! str_contains((string) $sale->shipping_details, $line)) {
                $sale->shipping_details = trim($sale->shipping_details."\n".$line);
            }
            $sale->shipping_status = 'shipped';
            if ($parcel->charge_payer === 'customer' && $parcel->customer_charge > 0) {
                $sale->shipping_charges = (float) $sale->shipping_charges + (float) $parcel->customer_charge;
                $sale->final_total = (float) $sale->final_total + (float) $parcel->customer_charge;
                $chargeAdded = true;
            }
            $sale->save();

            $util = app(TransactionUtil::class);
            if ($chargeAdded) {
                $util->updatePaymentStatus($sale->id, $sale->final_total);
            }
            $util->activityLog($sale->fresh(), 'edited', $before, ['update_note' => $line]);
        });

        if ($chargeAdded) {
            SellCreatedOrModified::dispatch($transaction->fresh()); // updates the accounts
        }
    }

    private function makeQuote(int $businessId, array $data, float $cod): array
    {
        return FardarRates::quote(
            DeliverySettings::get($businessId), $data['zone'], (float) $data['weight'],
            (float) ($data['length'] ?? 0), (float) ($data['width'] ?? 0), (float) ($data['height'] ?? 0), $cod
        );
    }

    private function findSale(int $businessId, $id): Transaction
    {
        return Transaction::with('contact')
            ->where('business_id', $businessId)
            ->where('type', 'sell')
            ->where('status', 'final')
            ->findOrFail($id);
    }

    /** What the customer still has to pay on this invoice. */
    private function balanceDue(Transaction $transaction): float
    {
        $paid = (float) app(TransactionUtil::class)->getTotalPaid($transaction->id);

        return round(max(0, (float) $transaction->final_total - $paid), 2);
    }

    /** A waybill of this sale that is on the way or delivered. */
    private function activeParcel(int $businessId, int $transactionId): ?DeliveryParcel
    {
        return DeliveryParcel::where('business_id', $businessId)
            ->where('transaction_id', $transactionId)
            ->where('api_status_code', 200)
            ->where('state', '!=', 'failed')
            ->orderByDesc('id')
            ->first();
    }

    /** +94 77 123 4567 -> 0771234567, the format Fardar accepts. */
    private function localPhone(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', $phone);
        if (strlen($digits) === 11 && str_starts_with($digits, '94')) {
            return '0'.substr($digits, 2);
        }

        return strlen($digits) === 9 ? '0'.$digits : $digits;
    }

    public function settings()
    {
        $this->checkSettingsAccess();

        return view('delivery.settings', [
            'settings' => DeliverySettings::get((int) session('user.business_id')),
            'webhookUrl' => $this->webhookUrl(),
            'webhookKeySet' => (string) config('services.fardar.webhook_key') !== '',
            'fardarConfigured' => $this->fardar->isConfigured(),
        ]);
    }

    public function saveSettings(Request $request)
    {
        $this->checkSettingsAccess();

        $rules = [
            'cod_over' => 'required|numeric|min:0',
            'cod_percent' => 'required|numeric|min:0|max:100',
            'volume_divisor' => 'required|numeric|min:1',
            'tax_percent' => 'required|numeric|min:0|max:100',
            'cities' => 'nullable|array',
            'cities.*.name' => 'nullable|string|max:100',
            'cities.*.zone' => ['nullable', Rule::in(array_keys(DeliverySettings::ZONES))],
        ];
        foreach (array_keys(DeliverySettings::ZONES) as $zone) {
            $rules["rates.$zone.first"] = 'required|numeric|min:0';
            $rules["rates.$zone.extra"] = 'required|numeric|min:0';
        }
        foreach (array_keys(DeliverySettings::BRANDS) as $brand) {
            $rules["senders.$brand.name"] = 'required|string|max:100';
            $rules["senders.$brand.address"] = 'required|string|max:255';
            $rules["senders.$brand.phone"] = 'required|string|max:50';
            $rules["senders.$brand.email"] = 'nullable|string|max:100';
        }
        $data = $request->validate($rules);

        $cities = [];
        foreach ($data['cities'] ?? [] as $city) {
            $name = trim((string) ($city['name'] ?? ''));
            if ($name !== '') {
                $cities[$name] = $city['zone'] ?? null;
            }
        }
        $data['cities'] = $cities;
        DeliverySettings::save((int) session('user.business_id'), $data);

        return redirect()->route('delivery.settings')->with('status', ['success' => 1, 'msg' => 'Delivery settings saved.']);
    }

    private function checkSettingsAccess(): void
    {
        if (! auth()->user()->can('business_settings.access')) {
            abort(403, 'Unauthorized.');
        }
    }

    private function webhookUrl(): string
    {
        $key = (string) config('services.fardar.webhook_key');

        return url('/delivery/webhook/status').($key !== '' ? '?key='.rawurlencode($key) : '');
    }

    /**
     * Public Tracking Portal home — customers can look up a shipment.
     */
    public function trackingPortalHome(Request $request)
    {
        $q = trim((string) $request->get('waybill', $request->get('q', '')));
        $error = null;
        $parcel = null;

        if ($q !== '') {
            $parcel = DeliveryParcel::with('transaction')
                ->where('api_status_code', 200)
                ->where(function ($query) use ($q) {
                    $query->where('waybill_no', $q)->orWhere('order_id', $q);
                })
                ->orderByDesc('id')
                ->first();

            if ($parcel) {
                return response()
                    ->view('delivery.tracking_portal', [
                        'parcel' => $parcel,
                        'mode' => 'result',
                        'search' => $q,
                        'error' => null,
                    ])
                    ->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
            }

            $error = 'No shipment found for “'.$q.'”. Check the Tracking ID / Waybill and try again.';
        }

        return response()
            ->view('delivery.tracking_portal', [
                'parcel' => null,
                'mode' => 'home',
                'search' => $q,
                'error' => $error,
            ])
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
    }

    /**
     * Public Tracking Portal shipment page (token deep-link from WhatsApp).
     */
    public function trackingPortalShow(string $token)
    {
        if (! DeliveryParcel::hasTrackingTokenColumn()) {
            return redirect()
                ->route('delivery.tracking_portal')
                ->with('status', [
                    'success' => 0,
                    'msg' => 'Tracking portal tokens are not available yet. Search by Waybill ID.',
                ]);
        }

        $parcel = DeliveryParcel::with('transaction')
            ->where('tracking_token', $token)
            ->firstOrFail();

        return response()
            ->view('delivery.tracking_portal', [
                'parcel' => $parcel,
                'mode' => 'result',
                'private' => true,
                'search' => $parcel->waybill_no,
                'error' => null,
            ])
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
    }

    /**
     * Legacy /track/{token} → Tracking Portal.
     */
    public function track(string $token)
    {
        return redirect()->route('delivery.tracking_portal.show', $token);
    }

    public function show($id)
    {
        $this->checkAccess();

        $parcel = DeliveryParcel::with(['transaction.contact', 'creator', 'productionJob'])
            ->where('business_id', session('user.business_id'))
            ->findOrFail($id);

        // Ensure older parcels get a tracking token
        if (empty($parcel->tracking_token)) {
            $parcel->trackingUrl();
            $parcel->refresh();
        }

        return view('delivery.show', [
            'parcel' => $parcel,
            'fardar' => $this->fardar,
        ]);
    }

    /**
     * Printable packing slip of a parcel sent to Fardar.
     */
    public function packingSlip(Request $request, $id)
    {
        $this->checkAccess();

        $parcel = DeliveryParcel::with('transaction')
            ->where('business_id', session('user.business_id'))
            ->findOrFail($id);

        return $this->slipView($request, $parcel, route('delivery.packing_slip', $parcel->id), route('delivery.show', $parcel->id));
    }

    /**
     * Packing slip from a sale. Uses its Fardar parcel when there is one.
     */
    public function packingSlipForSale(Request $request, $transactionId)
    {
        $this->checkAccess();

        $businessId = (int) session('user.business_id');
        $transaction = Transaction::with('contact')
            ->where('business_id', $businessId)
            ->where('type', 'sell')
            ->findOrFail($transactionId);

        $parcel = $this->activeParcel($businessId, (int) $transaction->id);
        if (! $parcel) {
            $contact = $transaction->contact;
            $parcel = new DeliveryParcel([
                'business_id' => $businessId,
                'transaction_id' => $transaction->id,
                'recipient_name' => $transaction->delivered_to ?: (optional($contact)->name ?: optional($contact)->supplier_business_name ?: 'Customer'),
                'recipient_contact_1' => optional($contact)->mobile ?: optional($contact)->landline,
                'recipient_contact_2' => optional($contact)->alternate_number,
                'recipient_address' => $this->buildAddress($contact, $transaction),
                'recipient_city' => optional($contact)->city,
                'amount' => $this->balanceDue($transaction),
            ]);
        }
        $parcel->setRelation('transaction', $transaction);

        return $this->slipView($request, $parcel, route('delivery.sale_packing_slip', $transaction->id),
            action([\App\Http\Controllers\SellController::class, 'index']));
    }

    private function slipView(Request $request, DeliveryParcel $parcel, string $formAction, string $backUrl)
    {
        $settings = DeliverySettings::get((int) $parcel->business_id);
        $transaction = $parcel->transaction;
        $brand = array_key_exists((string) $request->get('brand'), DeliverySettings::BRANDS)
            ? $request->get('brand')
            : $parcel->brandKey();

        $sizes = [
            '4x6' => ['4 × 6 in label', 4, 6, 'in'],
            '4x4' => ['4 × 4 in label', 4, 4, 'in'],
            '100x150' => ['100 × 150 mm label', 100, 150, 'mm'],
            'a6' => ['A6', 105, 148, 'mm'],
            'a5' => ['A5', 148, 210, 'mm'],
            'a4' => ['A4', 210, 297, 'mm'],
        ];
        $landscape = $request->get('orientation') === 'landscape';
        $sizeKey = (string) $request->get('size', '4x6');
        if (isset($sizes[$sizeKey])) {
            [, $width, $height, $unit] = $sizes[$sizeKey];
            if ($landscape) {
                [$width, $height] = [$height, $width];
            }
        } else {
            $sizeKey = 'custom';
            $width = (float) $request->get('width') ?: 4;
            $height = (float) $request->get('height') ?: 6;
            $unit = in_array($request->get('unit'), ['mm', 'in', 'cm'], true) ? $request->get('unit') : 'in';
        }

        $items = collect();
        if ($transaction) {
            $transaction->load(['sell_lines' => function ($q) {
                $q->whereNull('parent_sell_line_id');
            }, 'sell_lines.product', 'sell_lines.product.unit', 'sell_lines.sub_unit']);
            $items = $transaction->sell_lines;
        }

        $sent = $parcel->exists && $parcel->isSynced();
        if ($sent) {
            $trackUrl = $parcel->trackingUrl();
        } elseif ($transaction) {
            if (empty($transaction->invoice_token)) {
                $transaction->invoice_token = app(\App\Utils\Util::class)->generateToken();
                $transaction->save();
            }
            $trackUrl = route('show_invoice', ['token' => $transaction->invoice_token]);
        } else {
            $trackUrl = null;
        }

        return view('delivery.packing_slip', [
            'parcel' => $parcel,
            'brand' => $brand,
            'sender' => $settings['senders'][$brand],
            'logo' => DeliverySettings::logo($brand),
            'items' => $items,
            'sent' => $sent,
            'orderNo' => optional($transaction)->invoice_no ?: $parcel->order_id,
            'code' => (string) ($sent ? $parcel->waybill_no : (optional($transaction)->invoice_no ?: $parcel->order_id)),
            'trackUrl' => $trackUrl,
            'sizes' => $sizes,
            'sizeKey' => $sizeKey,
            'landscape' => $landscape,
            'width' => $width,
            'height' => $height,
            'unit' => $unit,
            'formAction' => $formAction,
            'backUrl' => $backUrl,
        ]);
    }

    public function searchSales(Request $request)
    {
        $this->checkAccess();

        $q = trim((string) $request->get('q', ''));
        $businessId = session('user.business_id');

        $sales = Transaction::with('contact')
            ->where('business_id', $businessId)
            ->where('type', 'sell')
            ->where('status', 'final')
            ->when($q !== '', function ($query) use ($q) {
                $query->where(function ($inner) use ($q) {
                    $inner->where('invoice_no', 'like', "%{$q}%")
                        ->orWhere('id', $q)
                        ->orWhereHas('contact', function ($c) use ($q) {
                            $c->where('name', 'like', "%{$q}%")
                                ->orWhere('mobile', 'like', "%{$q}%");
                        });
                });
            })
            ->orderByDesc('id')
            ->limit(20)
            ->get()
            ->map(function (Transaction $t) {
                return [
                    'id' => $t->id,
                    'invoice_no' => $t->invoice_no,
                    'customer' => optional($t->contact)->name,
                    'mobile' => optional($t->contact)->mobile,
                    'brand' => DeliverySettings::BRANDS[DeliverySettings::brand($t->document_brand)],
                    'total' => (float) $t->final_total,
                    'date' => \Carbon\Carbon::parse($t->transaction_date)->format('Y-m-d'),
                ];
            });

        return response()->json(['data' => $sales]);
    }

    /**
     * Fardar Reverse API callback — updates parcel tracking status.
     */
    public function statusWebhook(Request $request)
    {
        $key = (string) config('services.fardar.webhook_key');
        if ($key !== '' && ! hash_equals($key, (string) $request->query('key'))) {
            return response()->json(['status' => 403, 'message' => 'Invalid key'], 403);
        }

        $waybillId = $request->input('waybill_id')
            ?? $request->input('waybill_no');
        $deliveryStatus = $request->input('delivery_status')
            ?? $request->input('current_status');
        $lastUpdate = $request->input('last_update_time');

        if (empty($waybillId) || empty($deliveryStatus)) {
            Log::warning('Fardar webhook missing fields', $request->all());

            return response()->json(['status' => 400, 'message' => 'Missing waybill_id or delivery_status'], 400);
        }

        $parcel = DeliveryParcel::where('waybill_no', $waybillId)->where('api_status_code', 200)->orderByDesc('id')->first();

        if (! $parcel) {
            Log::info('Fardar webhook for unknown waybill', [
                'waybill_id' => $waybillId,
                'status' => $deliveryStatus,
            ]);

            return response()->json(['status' => 404, 'message' => 'Waybill not found'], 404);
        }

        $previousStatus = $parcel->current_status;

        $parcel->current_status = $deliveryStatus;
        $updatedAt = $lastUpdate ? strtotime((string) $lastUpdate) : false;
        $parcel->last_update_time = $updatedAt ? date('Y-m-d H:i:s', $updatedAt) : now();
        $parcel->pushStatusHistory($deliveryStatus, $parcel->last_update_time);
        $parcel->save();

        if ($parcel->transaction_id) {
            Transaction::where('id', $parcel->transaction_id)->update([
                'shipping_status' => $parcel->shippingStatus(),
            ]);
        }

        try {
            app(DeliveryTrackingNotifier::class)->notifyStatusUpdate($parcel->fresh(), $previousStatus);
        } catch (\Throwable $e) {
            Log::warning('Delivery status WhatsApp failed: '.$e->getMessage(), [
                'parcel_id' => $parcel->id,
            ]);
        }

        return response()->json(['status' => 200, 'message' => 'Updated']);
    }

    protected function buildAddress(?Contact $contact, ?Transaction $transaction): string
    {
        $parts = [];

        if ($transaction && ! empty($transaction->shipping_address)) {
            return trim($transaction->shipping_address);
        }

        if (! $contact) {
            return '';
        }

        foreach (['address_line_1', 'address_line_2', 'city', 'state', 'zip_code', 'country'] as $field) {
            if (! empty($contact->{$field})) {
                $parts[] = $contact->{$field};
            }
        }

        if (empty($parts) && ! empty($contact->shipping_address)) {
            return trim($contact->shipping_address);
        }

        return implode(', ', $parts);
    }
}
