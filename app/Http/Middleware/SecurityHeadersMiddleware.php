<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SecurityHeadersMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if ($request->is('api/v1/media/*')) {
            /** @var array<int, string> $allowedOrigins */
            $allowedOrigins = array_values(array_unique(array_filter(config('cors.allowed_origins', []))));

            // Signed media URLs are short-lived bearer links. Allowing every frame
            // ancestor keeps the in-app PDF reader working when the frontend is
            // served from a different host or port than the configured CORS list.
            $response->headers->set('Content-Security-Policy', 'frame-ancestors *');
            $response->headers->set('Cross-Origin-Resource-Policy', 'cross-origin');
            $response->headers->remove('X-Frame-Options');

            // Never reflect an untrusted Origin alongside allow-credentials.
            $origin = $request->headers->get('Origin');
            if ($origin && in_array($origin, $allowedOrigins, true)) {
                $response->headers->set('Access-Control-Allow-Origin', $origin);
                $response->headers->set('Access-Control-Allow-Credentials', 'true');
                $response->headers->set('Vary', 'Origin');
            }
        } else {
            $response->headers->set('X-Frame-Options', 'SAMEORIGIN');
        }
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-XSS-Protection', '1; mode=block');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');

        // Force HSTS in production or staging
        if (config('app.env') === 'production' || $request->isSecure()) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains; preload');
        }

        return $response;
    }
}
