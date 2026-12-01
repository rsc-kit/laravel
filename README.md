# rsc-kit for Laravel

React Server Components with Laravel behind them. The renderer owns the request
— routing, rendering, prerendering, static serving — and calls back here for
the data, the session, and whether a route may render at all.

This is the Laravel backend for [rsc-kit](https://github.com/rsc-kit/rsc-kit).
The engine is `@rsc-kit/core` on npm and is backend-agnostic; this package is
about 400 lines of PHP that answers its questions.

```sh
composer require rsc-kit/laravel
```

## What you get

- **React Server Components** — server-rendered React, no client JS for a server component
- **File-based routing** — the file tree is the route table; no routes to declare
- **PHP callables** — reach Eloquent, auth and sessions from a server component with `rpc()`, typed from the PHP signature
- **Server actions** — a class under `app/Rsc/Actions` becomes a `"use server"` function the browser calls, with your validation
- **Your middleware, per route** — `auth`, `verified`, `throttle:60,1`, `can:update,post`, run through Laravel's own pipeline
- **Streaming HTML** — Suspense boundaries fill in progressively
- **Partial prerendering** — a static shell at build time, the rest streamed
- **Parallel routes and interception** — `@folder` slots, `(.)` modals
- **Typed routes** — the build writes the urls it found, so a link to a page that does not exist fails the typecheck
- **Refresh on change** — a section names what it refreshes on; `Rsc::changed("team:$id:repos")` from a webhook or a job refreshes it in every open tab, with nothing polling. Instant with Laravel's broadcasting (Reverb, Pusher, Soketi).

## How it fits together

Two processes. The renderer serves the browser; Laravel answers it.

```
browser  →  renderer  ──render──▶  React
                │
                ├─ before rendering:  POST /__rsc/host-call  {"function":"__rsc.middleware","args":[["auth"]]}
                └─ during rendering:  POST /__rsc/host-call  {"function":"Orders.recent","args":[5]}
                                              │
                                              ▼
                                        your Laravel app
```

Both are the same endpoint, and it is not registered until you give it a
secret (`RSC_HOST_CALL_SECRET`, sent by the renderer as `X-Rsc-Host-Secret`).
It runs registered functions by name with none of your routing in front of
it, so keep it unreachable from outside as well as authenticated: restrict
the path at the web server, or bind it to loopback. The wire format is in
[PROTOCOL.md](PROTOCOL.md).

To rotate the secret without a refused call, give Laravel the new value with
the old one as `RSC_HOST_CALL_SECRET_PREVIOUS` - it answers either - then the
renderer the new value, then remove `RSC_HOST_CALL_SECRET_PREVIOUS`.

There is no PHP-side rendering, no socket and no process for PHP to
supervise. Vite is the renderer in development; `vite build` writes a Nitro
server to `.output/` for production. Either process can face the browser:
the renderer forwards urls it does not own to Laravel, and Laravel hands
what it does not route to the renderer (in development through
`public/rsc-hot`, or with `RSC_RENDERER_URL`). Per url, if the React tree
has it, React renders it; otherwise Laravel does.

## Quick start

```sh
composer require rsc-kit/laravel
php artisan rsc:install
```

`rsc:install` does the PHP half itself — publishes `config/rsc.php`, generates
`RSC_HOST_CALL_SECRET` and `RSC_SIGNING_SECRET` into your `.env` — and runs `rsc-kit init` for the
JavaScript half. Nothing you already have is overwritten: where a file exists,
the exact edit is printed for you to make instead.

With [Laravel Boost](https://github.com/laravel/boost) installed, it also adds
`rsc-kit/laravel` to `packages` in `boost.json` and runs `boost:update`, which
installs the `laravel-rsc-development` skill for your agents. Boost installs a
package's skill only once the app has opted in, and `composer update` never
asks. With that line in place, every `composer update` keeps the skill
current. An app set up before 0.21 adds it by hand:

```json
"packages": ["rsc-kit/laravel"]
```

Then run `php artisan boost:update`.

A function your components can call — any public method of a class under
`app/Rsc`, named `Class.method`, resolved through the container:

```php
// app/Rsc/Posts.php
namespace App\Rsc;

class Posts
{
    public function latest(): array
    {
        return Post::latest()->take(5)->get()->all();
    }
}
```

A method takes services as a controller's does, and the call's arguments are
what is left:

```php
public function register(RegisterRequest $request, RegisterUser $register): void
{
    $register->execute($request->validated());
}

public function rename(#[CurrentUser] User $user, string $name): void
{
    $user->update(['name' => $name]);
}
```

The browser sends the form and the name. It cannot send the service or the
user, and the generated function has no argument for either. A guest is answered
401 where `#[CurrentUser]` is not nullable. A model, an enum, a date or a data
object is never injected: take an id, and find it.

A plain `Request` is the call's own, as in a controller: its input is the form's
fields, and it carries the visitor's session, user and address. It is not
validated - take a `FormRequest` for that.

```php
public function logout(Request $request): RedirectResponse
{
    Auth::logout();
    $request->session()->invalidate();
    $request->session()->regenerateToken();

    return to_route('home');
}
```

A page that calls it:

```tsx
// resources/js/app/page.tsx
export default async function Home() {
  const posts = await rpc<Post[]>('Posts.latest');

  return (
    <main>
      {posts.map((p) => <article key={p.id}><h2>{p.title}</h2></article>)}
    </main>
  );
}
```

Guarding a route, without declaring one:

```ts
// resources/js/app/admin/middleware.ts
export const middleware = ['auth', 'can:update,post'];
```

Those are ordinary Laravel middleware, run through Laravel's own pipeline. The
renderer asks before anything at or below that route renders — a page frozen
at build time included — and a refusal is the answer to the request. It fails
closed: only a pipeline that reached its end lets the page render.

They run against the page's request, not the host call's: its url, the
route's parameters and the visitor's address. `signed` checks the link the
visitor followed, `throttle` counts each visitor once per page load, and
`can:update,post` is handed the `{post}` the route bound — through
`Route::bind` or `Route::model`, since a page has no controller signature to
bind implicitly from. Every host call makes `$request->ip()` the visitor's.
`$request->prefetch()` is true for a page the visitor has not opened yet,
and `$request->draft()` for an editor in draft mode, so a function may answer
with what is not published:

```php
Post::query()->when(! $request->draft(), fn ($q) => $q->whereNotNull('published_at'))->get();
```

A server action, with its guards:

```sh
php artisan make:rsc-action Orders --method=cancel --auth --can=update,Order --revalidate=orders
```

```php
// app/Rsc/Actions/Orders.php
namespace App\Rsc\Actions;

use Illuminate\Routing\Attributes\Controllers\Middleware;
use RscKit\Rsc;

class Orders
{
    #[Middleware('auth')]
    public function cancel(CancelOrder $request): void
    {
        $request->order()->cancel();

        Rsc::revalidate('orders');
    }
}
```

The build writes a `"use server"` module per class, so a client component
imports `* as orders` from `server-actions/orders` and calls
`orders.cancel(id)`. A class in a folder is a module in the same folder,
`Billing/Invoices` is `server-actions/billing/invoices`, and an invokable
class is its module's default export. `Rsc::revalidate('orders')` sends the
re-rendered section back with the action's answer.

## Refusing

Laravel's own `#[Middleware]`, `#[Authorize]` and `#[WithoutMiddleware]`
(`Illuminate\Routing\Attributes\Controllers`) go on a class or a method, as they
do on a controller:

```php
#[Middleware('auth')]
class Orders
{
    #[Authorize('cancel', Order::class)]
    public function cancel(int $id): void { /* … */ }
}
```

Name a class in `#[Authorize]`: a call has no route to bind a model from, so a
policy on one order is `Gate::authorize('cancel', $order)` in the method. A
guard PHP cannot make, usually a forgotten or wrong `use`, fails
`rsc:host-manifest` and the call, rather than being ignored.

A callable may answer as a controller does. `redirect()`, `to_route()` and
`back()` are performed - `back()` is the page the form was posted from - and a
`Responsable` such as Fortify's `LoginResponse` is asked what it is. A
`JsonResponse` is its data. Any other response fails loudly: a page renders the
rest.

```php
public function store(LoginRequest $request, AuthenticatedSessionController $fortify): Responsable
{
    return $fortify->store($request);
}
```

What is thrown reaches the render as itself rather than as a broken page:

| thrown in PHP | the render gets |
| --- | --- |
| `AuthenticationException` | 401, the engine's authentication error |
| `AuthorizationException` | 403 |
| `ValidationException` | 422, each message under its input on the form that submitted |
| `abort(404)` | the app's `not-found.tsx`, a real 404 |
| a middleware `abort(429, 'Slow down')` | its own status — throttle's 429 stays a 429 |
| `Rsc::refuse('Still in use', ['blockers' => $links])` | the message and the data, 409 by default |
| `HttpResponseException` | its response, as if returned |

An action shows an `abort()`'s message to the visitor as it is written, so give
it one: `abort(429, 'Slow down')`. Without one the form says "Refused.". Only a
failure, below, is replaced by the app's generic message.

Anything else is a failure: reported to Laravel's log and answered 500. With
`app.debug` on, the answer also carries the exception's class, message and
trace, and the renderer shows them under its own stack — so a failed `rpc()`
points at the line of PHP that threw. Never in production.

## Public forms

A form anyone may fill in, such as a contact form or a sign-up, is drawn from a
`FormRequest`, with no schema in TypeScript. Type-hint the request on an action
under `app/Rsc/Actions`:

```php
class Contact
{
    public function send(SendContact $request): void
    {
        Message::create($request->validated());
    }
}
```

and hand the action the build generates from it, `send` in
`server-actions/contact`, to `@rsc-kit/press`:

```ts
import { send } from '../server-actions/contact'

export const contact = defineBlueprint({ name: 'contact', actions: { create: send }, theme: shadcn })
```

`php artisan make:rsc-action Contact --method=send --form` writes all three: the
request, the action taking it, and `resources/js/forms/contact.ts`.

The fields come from `rules()` in order. `required`, the type rules, `email`,
`url`, `date`, `min`, `max`, `size`, `between` and `in` become the browser's
checks. Everything else is Laravel's alone, and its 422 shows under the field.
[Public forms on Laravel](https://docs.rsc-kit.dev/hosts/laravel/#public-forms)
has the whole recipe.

## Commands

| command | what it does |
| --- | --- |
| `rsc:install` | publishes `config/rsc.php`, generates both secrets, runs `rsc-kit init` for the JavaScript half (`--skip-js` for the PHP half only) |
| `rsc:prune-versions` | deletes `refreshOn` versions nobody changed in `rsc.versions_keep_days` (database mode); schedule it daily |
| `rsc:host-manifest` | writes `rsc-host.json` — `actions`, `functions`, and their `types` and `defs` from the PHP signatures. `vite.config.ts` runs it as dev and every build start (`rscKit({ hostManifest })`) |
| `make:rsc-action` | a server action under `app/Rsc/Actions`, or with `--rpc` a class for `rpc()` under `app/Rsc`; `--method`, `--auth`, `--can`, `--middleware`, `--revalidate`, and `--form` for a public form with its `FormRequest` and `resources/js/forms` file. Writes the manifest too |
| `rsc:cache` / `rsc:clear` | cache the discovered callables for production; run by `optimize` and `optimize:clear`, and `about` says whether it has been |

## Requirements

- PHP 8.3+
- Laravel 13+
- [Bun](https://bun.sh) or Node 24+, for the renderer and the build
- Vite 8 — the plugin needs it, and a Laravel application ships an older one
- React 19
- `@rsc-kit/core` ^0.24 — this release's pairing (`RscKitServiceProvider::ENGINE_CONSTRAINT`); `rsc:install` checks the installed version

## Tests

`vendor/bin/pest --compact` covers discovery, the endpoint's contract and the
middleware runner. CI also runs rsc-kit's conformance suite against this
adapter on every change: `tests/Conformance` registers the functions it calls
the way an app would. Rendering is the engine's, and its tests live there.

## Documentation

Guides and the full API at **[docs.rsc-kit.dev/hosts/laravel](https://docs.rsc-kit.dev/hosts/laravel)**.

## Support

Issues and discussion at [rsc-kit/laravel](https://github.com/rsc-kit/laravel).
