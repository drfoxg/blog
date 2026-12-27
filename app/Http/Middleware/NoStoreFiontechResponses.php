<?php

namespace App\Http\Middleware;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class NoStoreFiontechResponses
{
    public function handle(Request $request, \Closure $next): Response
    {
        $response = $next($request);

        if ($request->is(
            'api/v2/contact-request',
            'api/v2/form-config',
            'api/v2/analytics-consent',
            'api/v2/subscription/*',
        )) {
            $response->headers->set('Cache-Control', 'no-store, private');
        }

        return $response;
    }
}
