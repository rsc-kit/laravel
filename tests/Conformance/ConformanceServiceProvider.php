<?php

namespace Tests\Conformance;

use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\ValidationException;
use RscKit\CallableRegistry;
use RscKit\Rsc;
use RuntimeException;

/**
 * The Conformance.* functions rsc-kit's suite calls, written the way an app
 * would write them on this package: so the suite checks what an app built on
 * it would send.
 *
 *     vendor/bin/testbench serve --port=8125
 *     npx -y -p @rsc-kit/core rsc-kit-conformance --endpoint http://127.0.0.1:8125/__rsc/host-call --secret test
 */
class ConformanceServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Conformance.guardedAction and publicAction are server actions, found
        // as an app's are: under the actions directory of this folder's Rsc.
        $this->app['config']->set('rsc.dir', __DIR__.'/Rsc');
    }

    public function boot(Router $router, CallableRegistry $registry): void
    {
        $router->aliasMiddleware('conformance-allow', fn (Request $request, Closure $next) => $next($request));
        $router->aliasMiddleware('conformance-deny', fn () => abort(403, 'Not for you.'));
        $router->aliasMiddleware('conformance-redirect', fn () => redirect('/conformance-login'));
        // The way any guard reads its page: the request it is handed, and its route.
        $router->aliasMiddleware('conformance-page', fn (Request $request, Closure $next) => $request->path() === 'conformance/orders/7' && $request->route('order') === '7'
            ? $next($request)
            : abort(403, 'Not this page.'));

        // A guard any backend can write: signed in is the header the suite sends.
        $router->aliasMiddleware('conformance-signed-in', fn (Request $request, Closure $next) => $request->header('Authorization') === 'Bearer conformance'
            ? $next($request)
            : throw new AuthenticationException);

        $registry->register('Conformance.ranGuarded', fn (): int => (int) Cache::get('conformance.guarded', 0));
        $registry->register('Conformance.echo', fn (mixed $value): mixed => $value);
        $registry->register('Conformance.emptyList', fn (): array => []);
        $registry->register('Conformance.time', fn (): Carbon => Carbon::parse('2026-01-02T03:04:05Z'));
        $registry->register('Conformance.noTime', fn (): ?Carbon => null);
        $registry->register('Conformance.unauthenticated', fn () => throw new AuthenticationException);
        $registry->register('Conformance.unauthorized', fn () => throw new AuthorizationException);
        $registry->register('Conformance.notFound', fn () => abort(404));
        $registry->register('Conformance.refuse', fn () => abort(429, 'Slow down.', ['Retry-After' => 30]));
        $registry->register('Conformance.refuseWithData', fn () => Rsc::refuse('Still in use', [
            'blockers' => [['id' => 7, 'href' => '/orders/7']],
        ]));
        $registry->register('Conformance.invalid', fn () => throw ValidationException::withMessages(['name' => 'The name field is required.']));
        $registry->register('Conformance.form', function (ConformanceForm $request): string {
            if ($request->input('email') === 'taken@example.com') {
                throw ValidationException::withMessages(['email' => 'That address is taken.']);
            }

            return $request->input('name');
        });
        $registry->register(
            'Conformance.update',
            fn (ConformanceUpdate $request, string $record): string => $record.':'.$request->input('name'),
        );
        $registry->register('Conformance.redirect', fn () => redirect('/login'));
        $registry->register('Conformance.revalidate', function (): string {
            Rsc::revalidate('orders');

            return 'ok';
        });
        $registry->register('Conformance.revalidateThenRedirect', function () {
            Rsc::revalidate('orders');

            return redirect('/login');
        });
        $registry->register('Conformance.fail', fn () => throw new RuntimeException('boom'));
        $registry->register('Conformance.change', function (): string {
            Rsc::changed('conformance:changed');

            return 'ok';
        });
        $registry->register('Conformance.authorization', fn (): ?string => request()->header('Authorization'));
        $registry->register('Conformance.cookie', fn (): ?string => request()->header('Cookie'));
        $registry->register('Conformance.ip', fn (): ?string => request()->ip());
        $registry->register('Conformance.userAgent', fn (): ?string => request()->userAgent());
        $registry->register('Conformance.login', function (): string {
            Cookie::queue('conformance_login', '1');

            return 'ok';
        });
        $registry->register('Conformance.prefetching', fn (): bool => request()->prefetch());
        $registry->register('Conformance.drafting', fn (): bool => request()->draft());
        $registry->register('Conformance.onPage', ConformanceOnPage::class);
        $registry->register('Conformance.double', fn (int $n): int => $n * 2);
        $registry->register('Conformance.invalidNested', fn () => throw ValidationException::withMessages([
            'address.city' => 'The city is required.',
            '' => 'The address could not be checked.',
        ]));
    }
}
