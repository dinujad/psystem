<?php

namespace App\Http\Middleware;

use App\Services\SystemActivity;
use Closure;
use Illuminate\Http\Request;

/** Notes the page or the action of a staff member after the answer is sent, so nobody waits for it. */
class TrackSystemActivity
{
    public function handle(Request $request, Closure $next)
    {
        return $next($request);
    }

    public function terminate(Request $request, $response): void
    {
        try {
            app(SystemActivity::class)->record($request, method_exists($response, 'getStatusCode') ? $response->getStatusCode() : 200);
        } catch (\Throwable $e) {
            \Log::warning('System activity not saved: '.$e->getMessage());
        }
    }
}
