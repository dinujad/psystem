<?php

namespace App\Http\Controllers;

use App\ProductionJob;
use App\Services\CustomerTracking;

/** The page the customer opens from the link: where the job is now. No login. */
class TrackController extends Controller
{
    public function show(string $token)
    {
        abort_unless(CustomerTracking::ready() && strlen($token) >= 20, 404);
        $job = ProductionJob::with('items')->where('track_token', $token)->firstOrFail();
        $business = \App\Business::orderBy('id')->first();

        return response()->view('production.track', ['t' => CustomerTracking::view($job), 'businessName' => $business ? $business->name : 'PrintWorks'])
            ->header('X-Robots-Tag', 'noindex');
    }
}
