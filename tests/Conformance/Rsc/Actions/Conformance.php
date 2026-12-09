<?php

namespace Tests\Conformance\Rsc\Actions;

use Illuminate\Routing\Attributes\Controllers\Middleware;
use Illuminate\Support\Facades\Cache;
use RscKit\PublicAction;

/**
 * The suite's server actions, one of each standing, discovered as an app's
 * are: a class under the actions directory, its methods the actions.
 */
class Conformance
{
    /** Lets through only "Authorization: Bearer conformance"; counts its runs where they outlive the request. */
    #[Middleware('conformance-signed-in')]
    public function guardedAction(string $value): string
    {
        Cache::increment('conformance.guarded');

        return $value;
    }

    #[PublicAction]
    public function publicAction(): string
    {
        return 'ok';
    }
}
