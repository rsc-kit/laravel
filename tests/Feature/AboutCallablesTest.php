<?php

use RscKit\RscKitServiceProvider;

/**
 * Without `rsc:cache` every host call discovers the callables again, which
 * costs a walk, a parse and a reflection of all of app/Rsc - so `about`
 * says whether the map is there, beside Laravel's own caches.
 */
it('says in about whether the callables are cached', function () {
    $path = RscKitServiceProvider::callablesCachePath();

    @unlink($path);

    $this->artisan('about', ['--only' => 'cache', '--json' => true])
        ->expectsOutputToContain('"rsc_callables":false')
        ->assertSuccessful();

    @mkdir(dirname($path), 0755, true);
    file_put_contents($path, '<?php return [];');

    try {
        $this->artisan('about', ['--only' => 'cache', '--json' => true])
            ->expectsOutputToContain('"rsc_callables":true')
            ->assertSuccessful();
    } finally {
        @unlink($path);
    }
});
