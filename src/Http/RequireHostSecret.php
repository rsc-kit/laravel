<?php

namespace RscKit\Http;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The secret, asked for before anything else on the endpoint runs.
 *
 * The controller checks it too, but the session middleware sits in front of
 * the controller: a post from anyone at all started a session, stored it and
 * was handed its cookie along with the 403. Refused here, a stranger costs
 * the application a string comparison.
 */
class RequireHostSecret
{
    public function __construct(private HostCallDispatcher $dispatcher) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->dispatcher->authorises($request->header(HostCallDispatcher::SECRET_HEADER))) {
            return new JsonResponse(['error' => 'Bad or missing host secret.'], 403);
        }

        return $next($request);
    }
}
