<?php

use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use RscKit\CallableRegistry;
use RscKit\Http\HostCallController;
use RscKit\Http\HostCallDispatcher;

/**
 * A prefetch is a page the visitor has not opened.
 *
 * The client fetches a page as its link comes into view, and every call that
 * render makes carries X-Rsc-Prefetch. Signed out, a settings link's `auth`
 * guard stored it as url.intended, and the next sign-in landed there instead
 * of on the dashboard. Its guards still run; nothing it does is kept.
 */
const PREFETCH_SESSION = 'prefetchprefetchprefetchprefetchprefetch';

beforeEach(function () {
    config()->set('rsc.host_call_secret', 'prefetch-secret');
    config()->set('session.driver', 'array');

    Route::post('/__rsc/host-call', HostCallController::class)->middleware('web');
    app()->forgetInstance(HostCallDispatcher::class);

    $registry = app(CallableRegistry::class);
    $registry->register('Guard.remember', function () {
        session()->put('url.intended', '/settings/appearance');

        return 'refused';
    });
    $registry->register('Shared.intended', fn () => session('url.intended'));
    $registry->register('Shared.status', fn () => session('status'));
    $registry->register('Status.flash', fn () => session()->flash('status', 'Saved.'));
    $registry->register('Prefetching', fn (): bool => request()->prefetch());
    $registry->register('Login', function (): string {
        Cookie::queue('remember', '1');

        return 'ok';
    });
});

function prefetchCall(string $function, bool $prefetch, ?string $render = null, ?array $body = null, ?array $page = null): TestResponse
{
    $header = fn (string $name) => 'HTTP_'.str_replace('-', '_', strtoupper($name));
    $server = ['CONTENT_TYPE' => 'application/json', $header(HostCallDispatcher::SECRET_HEADER) => 'prefetch-secret'];

    if ($prefetch) {
        $server[$header(HostCallDispatcher::PREFETCH_HEADER)] = '1';
    }

    if ($render !== null) {
        $server[$header(HostCallDispatcher::RENDER_HEADER)] = $render;
    }

    if ($page !== null) {
        $server[$header(HostCallDispatcher::PAGE_HEADER)] = json_encode($page);
    }

    return test()
        ->withCookie(config('session.cookie'), PREFETCH_SESSION)
        ->call('POST', '/__rsc/host-call', [], [], [], $server, json_encode($body ?? ['function' => $function, 'args' => []]));
}

it('keeps nothing a prefetch wrote to the session', function () {
    prefetchCall('Guard.remember', prefetch: true)->assertJson(['result' => 'refused']);

    prefetchCall('Shared.intended', prefetch: false)->assertJson(['result' => null]);
});

it('never takes an action for a prefetch, whatever it carries', function () {
    $page = ['url' => '/settings', 'params' => []];

    prefetchCall('Prefetching', prefetch: true, page: $page)->assertJson(['result' => false]);
    prefetchCall('Guard.remember', prefetch: true, page: $page)->assertOk();

    prefetchCall('Shared.intended', prefetch: false)->assertJson(['result' => '/settings/appearance']);
});

it('keeps what a visit wrote', function () {
    prefetchCall('Guard.remember', prefetch: false)->assertOk();

    prefetchCall('Shared.intended', prefetch: false)->assertJson(['result' => '/settings/appearance']);
});

it('keeps nothing a batched prefetch wrote either', function () {
    prefetchCall('', prefetch: true, body: ['calls' => [['function' => 'Guard.remember', 'args' => []]]])
        ->assertOk()
        ->streamedContent();

    prefetchCall('Shared.intended', prefetch: false)->assertJson(['result' => null]);
});

it('leaves a flash for the page the visitor opens', function () {
    prefetchCall('Status.flash', prefetch: false)->assertOk();

    // Every call of the prefetch's render sees it, as a visit's would.
    prefetchCall('Shared.status', prefetch: true, render: 'prefetch')->assertJson(['result' => 'Saved.']);
    prefetchCall('Shared.status', prefetch: true, render: 'prefetch')->assertJson(['result' => 'Saved.']);

    // And it is still there for the click.
    prefetchCall('Shared.status', prefetch: false, render: 'visit')->assertJson(['result' => 'Saved.']);
    prefetchCall('Shared.status', prefetch: false, render: 'after')->assertJson(['result' => null]);
});

it('answers $request->prefetch(), and only past the secret', function () {
    prefetchCall('Prefetching', prefetch: true)->assertJson(['result' => true]);
    prefetchCall('Prefetching', prefetch: false)->assertJson(['result' => false]);

    expect(request()->prefetch())->toBeFalse();
});
