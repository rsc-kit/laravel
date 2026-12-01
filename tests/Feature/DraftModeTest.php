<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use RscKit\CallableRegistry;
use RscKit\Http\HostCallController;
use RscKit\Http\HostCallDispatcher;
use RscKit\RouteMiddleware;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Draft mode is the renderer's: it checks the editor's signed cookie and says
 * so on every call with X-Rsc-Draft. The app asks $request->draft(), beside
 * Laravel's own $request->prefetch(), and may answer with what is not
 * published yet.
 */
beforeEach(function () {
    config()->set('rsc.host_call_secret', 'draft-secret');

    Route::post('/__rsc/host-call', HostCallController::class);
    app()->forgetInstance(HostCallDispatcher::class);

    app(CallableRegistry::class)->register('Drafting', fn (Request $request): bool => $request->draft());
});

function draftCall(string $function, bool $draft, array $args = [], ?array $page = null): TestResponse
{
    $header = fn (string $name) => 'HTTP_'.str_replace('-', '_', strtoupper($name));
    $server = ['CONTENT_TYPE' => 'application/json', $header(HostCallDispatcher::SECRET_HEADER) => 'draft-secret'];

    if ($draft) {
        $server[$header(HostCallDispatcher::DRAFT_HEADER)] = '1';
    }

    if ($page !== null) {
        $server[$header(HostCallDispatcher::PAGE_HEADER)] = json_encode($page);
    }

    return test()->call('POST', '/__rsc/host-call', [], [], [], $server, json_encode(['function' => $function, 'args' => $args]));
}

it('says a call is for an editor in draft mode when the renderer does', function () {
    draftCall('Drafting', draft: true)->assertJson(['result' => true]);
    draftCall('Drafting', draft: false)->assertJson(['result' => false]);
});

it('says the same to every call of a batch', function () {
    $header = 'HTTP_'.str_replace('-', '_', strtoupper(HostCallDispatcher::DRAFT_HEADER));

    $body = test()->call('POST', '/__rsc/host-call', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_RSC_HOST_SECRET' => 'draft-secret',
        $header => '1',
    ], json_encode(['calls' => [['function' => 'Drafting', 'args' => []], ['function' => 'Drafting', 'args' => []]]]))->streamedContent();

    expect(collect(explode("\n", trim($body)))->map(fn ($line) => json_decode($line, true)['result'])->all())->toBe([true, true]);
});

it('is never believed from a visitor on one of the app\'s own routes', function () {
    Route::get('/preview', fn (Request $request) => ['draft' => $request->draft()]);

    test()->get('/preview', [HostCallDispatcher::DRAFT_HEADER => '1'])->assertExactJson(['draft' => false]);
});

it('carries to the request a page\'s guards are run against', function () {
    app('router')->aliasMiddleware('drafts-only', fn (Request $request, Closure $next) => $request->draft() ? $next($request) : abort(403, 'Not a draft.'));

    $call = Request::create('/__rsc/host-call', 'POST');
    $call->attributes->set(HostCallDispatcher::DRAFT_ATTRIBUTE, true);
    app()->instance('request', $call);

    expect(app(RouteMiddleware::class)->run(['drafts-only'], ['url' => 'http://localhost/posts/1', 'params' => []]))->toBeTrue();

    $call->attributes->set(HostCallDispatcher::DRAFT_ATTRIBUTE, false);

    expect(fn () => app(RouteMiddleware::class)->run(['drafts-only'], ['url' => 'http://localhost/posts/1', 'params' => []]))->toThrow(HttpException::class);
});
