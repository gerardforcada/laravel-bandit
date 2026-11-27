<?php

namespace Forcada\Bandit\Http\Middleware;

use Closure;
use Forcada\Bandit\Bandit;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps shared caches from storing a response that is specific to one visitor: one in
 * which a variant was just chosen, so it carries that visitor's cookie, or one served to
 * a bot. Every other response depends only on the assignment cookie and stays cacheable
 * under a key that includes it.
 */
final class GuardSharedCaches
{
    public function __construct(private readonly Bandit $bandit) {}

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! $this->bandit->cacheable()) {
            $response->headers->set('Cache-Control', 'private, no-store');
        }

        return $response;
    }
}
