<?php

use Illuminate\Support\Facades\Route;
use RscKit\Http\RendererProxy;

/**
 * With `route:cache`, the pages are in the cached table already: the command
 * boots a fresh application, the package registers them there, and they are
 * compiled with the rest. Registering them again on every request - every
 * host call included - rebuilt the same routes for nothing.
 */
function renderPagesWith(bool $cacheIsNewer): array
{
    $dir = sys_get_temp_dir().'/rsc-cached-routes-'.getmypid();
    @mkdir($dir);
    $manifest = $dir.'/routes.json';
    $cache = $dir.'/routes-v7.php';

    file_put_contents($manifest, json_encode(['routes' => [
        ['segments' => [['type' => 'static', 'value' => 'from-the-tree']]],
    ]]));
    // A cached table with nothing in it: whether the pages are registered
    // is then all this package's doing.
    file_put_contents($cache, '<?php');
    touch($manifest, time() - 10);
    touch($cache, $cacheIsNewer ? time() : time() - 20);
    clearstatcache();

    // Another file's table travels in this variable too, set as that file
    // loads: it is put back as it was, not cleared.
    $before = getenv('RSC_TEST_ROUTES_MANIFEST');

    putenv('RSC_TEST_ROUTES_MANIFEST='.$manifest);
    putenv('APP_ROUTES_CACHE='.$cache);

    try {
        test()->reloadApplication();

        expect(app()->routesAreCached())->toBeTrue();

        return array_values(array_filter(
            Route::getRoutes()->getRoutes(),
            fn ($route) => $route->uri() === 'from-the-tree' && str_starts_with($route->getActionName(), RendererProxy::class),
        ));
    } finally {
        putenv($before === false ? 'RSC_TEST_ROUTES_MANIFEST' : 'RSC_TEST_ROUTES_MANIFEST='.$before);
        putenv('APP_ROUTES_CACHE');
        @unlink($manifest);
        @unlink($cache);
        @rmdir($dir);
    }
}

it('leaves the pages to a cached route table written after the build', function () {
    expect(renderPagesWith(cacheIsNewer: true))->toBeEmpty();
});

it('registers them when the build is newer than the cached table', function () {
    expect(renderPagesWith(cacheIsNewer: false))->toHaveCount(1);
});
