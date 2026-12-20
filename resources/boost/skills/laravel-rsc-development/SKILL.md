---
name: laravel-rsc-development
description: "Builds React Server Component pages in front of a Laravel app with rsc-kit — pages and layouts under resources/js/app, rpc() calls into app/Rsc, server actions in app/Rsc/Actions, middleware.ts guards, forms, Suspense slots, and the dev and production setup."
license: MIT
metadata:
  author: rsc-kit
---

# rsc-kit for Laravel

## When to Apply

Activate this skill when:

- Creating or changing a page, layout or component under `resources/js/app`
- Reading Laravel data from a page with `rpc()`
- Writing a server action, a form, or a button that calls an action
- Guarding a route with `middleware.ts`
- Keeping a page current when data changes outside the tab - a webhook, a
  job, another user - instead of polling
- Deciding where a Suspense boundary goes, or why the build refused a route
- Setting up development, tests or a production deploy

## Rules

Follow these on every change; each is explained below.

- **A change is not done without its test.** Pest for the callables and actions
  under `app/Rsc` (their refusals included); `createTestApp` for pages. Run
  `php artisan test` and the JavaScript typecheck before saying it is done.
- **A new setting goes in `config/` and `.env.example`.** Read it with
  `config()`, never `env()` outside a config file - Laravel's rule, kept here.
- **Pages paint at once.** A page is synchronous; each `rpc()` read is an async
  component under its own `<Suspense>`. Not `loading.tsx` to hide a slow read.
- **Server components call `rpc()` directly** - never `fetch` the app's own
  Laravel routes from them.
- **Live data:** `refreshOn` on the section and `Rsc::changed()` where the data
  changes, after the transaction commits. `usePolling` only for data nothing
  can announce.
- **Authorisation lives in the callable** - `#[Middleware('auth')]`, `#[Authorize]`, a
  policy - never only in the component that shows the button.
- **Every server action says who may call it** (rsc-kit/laravel 0.38, core
  0.52): a guard, or `#[PublicAction]` when anyone may - a contact form, a
  newsletter sign-up. One that says neither fails the build.
- **Links and redirects are typed:** ``<Link href={`/orders/${id}`}>``, a
  template literal, so a renamed page fails the typecheck.
- **Metadata is `export const metadata`**, never tags in a page's markup. A
  page's own share image is a file beside it, not a tag:
  `resources/js/app/pricing/opengraph-image.png` (and `twitter-image.png`) is
  the card for `/pricing` and the pages under it, the nearest folder winning -
  a route group such as `(marketing)` counts as a folder, and `[slug]/` covers
  every page it answers. A page that exports `openGraph.images` replaces the
  site's image rather than adding a second `og:image` behind it; the nearer of
  the file and the export wins, and in the same folder the file does.
  Share urls need the site's address: `metadataBase: process.env.APP_URL` in
  the root layout's metadata, which the renderer reads from the app's `.env`.
  Unset or empty is no base and the urls stay relative, so the line is safe
  where `APP_URL` exists only at runtime; in dev a relative share url with no
  base warns once. A stored page is not rendered again, so the build lists every
  stored page whose share urls it left relative: give the build `APP_URL` too.
  A build that cannot be given the address (one build, many domains) leaves the
  pages to their first visit instead - `export const revalidate = 31536000` and
  `export const prerender = false` in the root layout - and each is kept from
  there with the runtime `APP_URL`.
- **Never edit generated files:** `resources/js/server-actions/`,
  `rsc-host.json`, `.rsc-kit/`. Change the PHP they are generated from.
- **Secrets are generated, never invented or committed:** `php artisan
  rsc:install` writes `RSC_HOST_CALL_SECRET` and `RSC_SIGNING_SECRET`.
- **Ask before guessing:** the `rsc-kit` MCP server's `rules` and `how_to`
  answer for the installed version.

## The Model

The renderer is the front door: a JavaScript process built by Vite with
`@rsc-kit/core` and Nitro. It routes, renders, prerenders and serves the
assets. Laravel answers what only Laravel can, on one private endpoint
(`/__rsc/host-call`):

- the data a page reads, through `rpc()`
- the server actions a client component calls
- whether a route may render, through `middleware.ts`

Every Laravel route still works: `/login`, a Blade page, a webhook or a file
under `/storage` is forwarded to Laravel. Per url, **if the React tree has it,
React renders it**; otherwise Laravel does.

A dynamic route at the root, `[team]/[app]`, has every url of two segments, so
with the renderer in front it also has Laravel's `/auth/github` and `/login/verify`:
it renders, says `notFound()`, and a page that said that is not handed to Laravel
(sign-in loops). Name the prefixes Laravel answers in `vite.config.ts`,
`rscKit({ backendPaths: ['/auth', '/login'] })`, and they are forwarded before
any page is asked - a prefix at a segment boundary, every method. A team called
`auth` is then unreachable. With Laravel in front your own routes already win.
Do not write catch-all `route.ts` files that forward by hand.

A url named there is never a page in the browser either: a `<Link>`, `visit()`
or `redirect()` to `/auth/github` loads the document and is never prefetched, so
a Laravel route that bounces on to GitHub works from a click and a hover does
not start the OAuth flow. Unnamed, the router fetches it as a page, the bounce
fails and nothing happens on the tap. The prefixes are written into
`rsc-routes.d.ts`, so `redirect('/auth/github')` needs no cast (`/authors` is
still refused). A redirect to another site works as written.

A whole segment in brackets is any one segment, for a Socialite route:
`backendPaths: ['/login/[provider]']` is `/login/google` and what is under it,
not `/login` itself, so the login page stays a page. Not the first segment, and
a page it would cover stops dev and the build.

There is no PHP-side rendering, no socket, no `route.php` and no worker for
PHP to supervise. Do not write any of those.

## Where Things Live

```
resources/js/app/            the route tree
├── layout.tsx               root layout
├── page.tsx                 /
├── orders/
│   ├── page.tsx             /orders
│   ├── orders.section.tsx   a region an action, or Rsc::changed(), can refresh
│   └── middleware.ts        Laravel middleware for /orders and below
├── [team]/                  dynamic segment: params.team
├── [...path]/               catch-all
├── (marketing)/             route group, no url segment
├── @modal/                  parallel route slot
├── error.tsx                must be "use client"
├── not-found.tsx            the app's 404 page
└── loading.tsx              rarely; see below
resources/js/server-actions/  one module per action class, written by the build; never edit
app/Rsc/                     classes rpc() calls, Class.method (config('rsc.dir'))
app/Rsc/Actions/             server actions (Actions under rsc.dir)
rsc-host.json                written by PHP: actions and function names
.rsc-kit/rsc-env.d.ts        declares rpc(), typed by those names
bootstrap/rsc/vite/          the build's generated code and route table
```

`config('rsc.dir')` moves the folder (0.33): `'dir' => app_path('Http/Rsc')`
keeps the callables beside the controllers. Discovery, `rsc:cache` and
`make:rsc-action` follow it, and the namespace comes from where it sits in
`app/` (`App\Http\Rsc`). A callable keeps its name - the class's short name -
so no page changes. `rsc.actions_dir` defaults to `Actions` under it.

A route group adds nothing to the url, so two groups can hold the same page:
`(home)/page.tsx` and `(preview)/(home)/page.tsx` are both `/`, and the build
stops naming both ("are both the page at /"). Give one a real directory:
`(preview)/home/page.tsx`.

A top-level directory is also a subdomain: `merchant.example.test/onboarding`
reaches `app/merchant/onboarding/page.tsx`, as `/merchant/onboarding` does -
once the site's host is named. `APP_URL` alone does not name it. Pass its
host to the plugin, which also covers Herd's `example.test`:

```ts
// vite.config.ts
export default defineConfig(({ mode }) => {
  const env = loadEnv(mode, process.cwd(), '')
  return { plugins: [rscKit({ hosts: [new URL(env.APP_URL).host] }), /* … */] }
})
```

A `metadataBase` also names it, but only as a literal, and it is for share
cards; do not add one for routing.
With no `app/merchant/` the subdomain is served by path - the home page - and
the dev server says "has no app/merchant/ - served by path". Add the
directory; nothing else. A session shared with the subdomain needs
`SESSION_DOMAIN=.example.test`.

A typed `href` is the folder path, so `<Link href="/merchant/orders">` goes to
`example.test/merchant/orders`. To link to the subdomain, a tenant or a
tenant's own domain, use `hostUrl` from `@rsc-kit/core/routes` (0.34+):

```tsx
hostUrl('merchant', '/orders')    // //merchant.example.test/orders - path typed as the pages under app/merchant
hostUrl(tenant.slug, '/settings') // //testbrand.example.test/settings - any string, path typed by app/[domain]
hostUrl('acme.com', '/settings')  // //acme.com/settings - a dot means a whole domain
hostUrl('/pricing')               // //example.test/pricing - back to the site from a subdomain
hostUrl('/merchant', '/orders')   // the same as 'merchant' (0.35+): the folder written as a path also autocompletes
```

Pass `hostUrl(...)` straight to `href`. Wrapped in a template literal it is a
plain `string`, and the typed path is lost.

The host is the first `rscKit({ hosts })` entry, so it is the `.test` host
locally and `APP_URL`'s in production. Do not build `//${slug}.${host}` by
hand or read the request host for links. Both addresses keep working; nothing
redirects between them.

## Reading Laravel Data

`rpc()` is a global the renderer installs. Never import it. It works in
server components during a render, and nowhere else.

```php
// app/Rsc/Orders.php — discovered by convention
namespace App\Rsc;

class Orders
{
    public function __construct(private OrderRepository $orders) {}

    public function recent(int $limit = 5): array
    {
        return $this->orders->forUser(auth()->user())->latest()->take($limit)->get()->all();
    }
}
```

```tsx
const orders = await rpc<Order[]>('Orders.recent', 5)
```

- The name is `Class.method`; an invokable class is reached by its class name.
- The call runs as the visitor: their cookie is forwarded, so `auth()->user()`
  is them. The class is resolved through the container.
- A method takes services after or before its arguments, as a controller's does
  (rsc-kit/laravel 0.28): `register(RegisterRequest $request, RegisterUser
  $register)` is called with the form alone, and `#[CurrentUser] User $user`
  is the visitor, a guest answered 401 unless it is nullable. Only a required
  class is injected. An enum, a date or a data object never is. In a read, a
  model never is either: take an id and find it, under the method's own
  authorization. In an action (0.30), `publish(Post $post)` is the `{post}` of
  the page the form was posted from, bound as a route binds it, after `auth`
  and before `can` - never an id the call sends; from no page it is a 404.
- `logout(Request $request)` works as in a controller (0.29): the
  `Illuminate\Http\Request` is the call's, its input the form's fields (none
  from a button), with the visitor's session, user and IP. Not validated; take
  a `FormRequest` for that. `request()` is still the host call's - use the
  parameter.
- The call is typed from the PHP signature, through `rsc-host.json`:
  `rpc('Orders.find', 7)` is the method's return type, and a wrong name or
  argument fails the typecheck. Make a class with
  `php artisan make:rsc-action Orders --rpc --method=recent`.
- Typed: `int`, `float`, `string`, `bool` parameters (nullable, defaults
  optional, variadic); a `FormRequest` argument in front from its `rules()`; a
  result that is a scalar, a backed enum, or a plain class with public typed
  properties. **Return a data object rather than an array** to type the
  result. `array`, models and collections stay `unknown`: write
  `rpc<Order[]>('Orders.recent')` for those.
- Sibling `rpc()` calls in one render go to Laravel as one batch, answered as
  each finishes.
- To find the PHP behind a call, go to the definition of `rpc` (Cmd+click the
  word `rpc`, 0.43+): it opens the method.
- A client component cannot call `rpc()`. It calls a server action.

## Pages Paint; Slots Wait

This is the default way to write a page. The page is a **synchronous**
component: its headings, copy and frames are the stored shell, painted at
once. Each `rpc()` read goes in its own async child, a "slot", under its own
`<Suspense>`, with a skeleton the shape of what it replaces:

```tsx
import { Suspense } from 'react'

export default function OrdersPage() {
  return (
    <section>
      <h1>Orders</h1>
      <Suspense fallback={<OrdersSkeleton rows={5} />}>
        <OrdersSlot />
      </Suspense>
    </section>
  )
}

async function OrdersSlot() {
  const orders = await rpc<Order[]>('Orders.recent', 5)

  return <OrderList orders={orders} />
}
```

A fast slot is not held back by a slow one, and each slot does its own read
and its own checks, so it can move or be refreshed on its own.

**Do not reach for `loading.tsx`.** It wraps the whole page in one boundary:
the heading waits with the data, the slowest read holds back the rest, a 404
or redirect decided under it may already have a 200 on the wire, and it sits
below its layout, so it does not cover a layout that waits. Keep it for a page
that is one read and nothing else.

A visitor with JavaScript off still gets what is inside a `<Suspense>`: the
streamed page sends them to `?_nojs=1`, answered whole, and the page never sees
`_nojs`. Do not add a `<noscript>` redirect of your own.

### What the build stores

The build renders every route, and asks Laravel what `rpc()` returns
(`@rsc-kit/core` 0.43, `rsc-kit/laravel` 0.27, with `hostManifest` in
`rscKit()`). A call whose answer is the same for everyone is answered at build time
and stored with the page. Do not mark anything: there is no attribute for it.

- A function that reads the visitor (`auth()`, a gate, the session, a cookie,
  a header, the address) or declares `#[Middleware]`, `#[Authorize]`
  or a `FormRequest` is left to the request, and its slot
  streams. The build report names the call and what it read.
- `await connection()` before a call keeps it per request. Use it for data
  that must be fresh on every load.
- A Pennant flag is decided for the signed-in user, so `Feature::active()`
  streams per visitor under `<Suspense>`. A flag decided for nobody,
  `Feature::for(null)->active()`, is answered at build and stored with the page.
- A stored answer lasts until the next build. No tag, `Rsc::changed()` or
  `cache()` refreshes a page stored whole; `export const revalidate` does it on
  a timer, and such a page is not stored at build.
- The build runs those functions, so it needs the database, and an exception
  in one fails the build with its message. **A function a page reads must never
  write**: the build would run the write.
- A raw `$_COOKIE`, or per-visitor state a package keeps outside Laravel, is
  not noticed, and the answer a guest gets is stored. Put `await connection()`
  before that call.
- No database in CI: `hostManifest: { command: [...], calls: false }`. The build
  then asks nothing, every `rpc()` streams, and a page awaiting one above every
  boundary fails the build.

A page that awaits a visitor's read above every boundary has nothing to store,
and the build fails naming the route and the call. Fix it by moving the read
into a slot. Slots stay the default even where a read is stored: if the function
starts reading the visitor, the slot streams instead of failing the build.

## Params

A page and a layout each receive `params` as a **promise**. A layout gets its
own segments' params and those above it. A route that lists no urls is stored
as one shell for every value, so a layout reads params under `<Suspense>`:

```tsx
export default function TeamLayout({ params, children }) {
  return (
    <>
      <Suspense fallback={null}>
        <TeamName params={params} />
      </Suspense>
      {children}
    </>
  )
}

async function TeamName({ params }) {
  const { team } = await params

  return (await rpc<Team>('Teams.find', team)).name
}
```

### The query string

A page that exports no `searchParams` schema is handed
`Promise<URLSearchParams>`. Read a value with `get`, under `<Suspense>` so the
rest of the page is still stored:

```tsx
export default function Login({ searchParams }: { searchParams: Promise<URLSearchParams> }) {
  return (
    <Suspense>
      <AuthError searchParams={searchParams} />
    </Suspense>
  )
}

async function AuthError({ searchParams }: { searchParams: Promise<URLSearchParams> }) {
  const error = (await searchParams).get('error')
  // …
}
```

Never type it `Promise<{ error?: string }>` and destructure: with no schema
behind it that is `undefined` on every request. From core 0.65 the typecheck
fails such a page in `.rsc-kit/rsc-pages.ts`, naming the page and what it
receives - which needs `".rsc-kit/**/*"` in tsconfig's `include`, not only
`.rsc-kit/*.d.ts`. For a parsed, typed object, export a `searchParams` schema
beside the page and type the props `PageProps<never, typeof searchParams>`
from `@rsc-kit/core/route-schema`.

### Several languages

The pages live under `app/[locale]/`, and `[locale]/layout.tsx` writes
`<html lang>` and lists the languages in `generateStaticParams`, which covers
every page beneath it: `[locale]/about/page.tsx` lists nothing and is stored
as `/en/about` and `/fr/about`. `/` is an `app/route.ts`, not a page: it reads
the locale cookie, else `Accept-Language`, and redirects. Never read
`headers()` or `cookies()` in the `[locale]` layout to pick the language;
every page would render per visitor. `alternates: { canonical, languages }`
in `metadata` renders the canonical and hreflang links.

Laravel is told the language as an argument, `rpc('Posts.show', locale, slug)`:
a host call forwards no `Accept-Language`, and a stored page's calls are made
at build as nobody. Check it against the supported list and call
`App::setLocale($locale)` in every function that translates - a render's calls
reach Laravel as one batch, so one that does not set it gets the previous
call's:

```php
public function show(string $locale, string $slug): array
{
    abort_unless(in_array($locale, ['en', 'fr'], true), 404);
    App::setLocale($locale);

    return Post::whereSlug($slug)->firstOrFail()->toArray();
}
```

The renderer writes the locale cookie unencrypted:
`$middleware->encryptCookies(except: ['locale'])` if Laravel reads it.

## Refusing

Attributes on a class or method, and the refusal reaches the page as itself:

```php
use Illuminate\Routing\Attributes\Controllers\Authorize;
use Illuminate\Routing\Attributes\Controllers\Middleware;

#[Middleware('auth')]
#[Middleware('throttle:60,1')]
class Orders
{
    #[Authorize('update', Order::class)]
    public function cancel(int $id): void { /* … */ }
}
```

These are Laravel's, as on a controller, `only`, `except` and
`#[WithoutMiddleware]` included. `#[Authorize]` takes a class: a call has no route
to bind a model from, so a policy on one order is `Gate::authorize('update',
$order)` in the method. **Before rsc-kit/laravel 0.28 `#[Authorize]` guarded
nothing** - there, use `#[Middleware('can:update,App\Models\Order')]`.
`RscKit\Attributes\Authenticated` and `Can` are gone in 0.28:
`#[Authenticated]` is `#[Middleware('auth')]`, `#[Authenticated('admin')]` is
`#[Middleware('auth:admin')]`, and `#[Can]` is `#[Authorize]`. A guard PHP cannot
make - one of those, a forgotten `use`, or `Illuminate\Routing\Controllers\Middleware`,
which is no attribute - fails `rsc:host-manifest` and the call, and names itself.

| in PHP | the page gets |
| --- | --- |
| `AuthenticationException` | 401 |
| `AuthorizationException` | 403 |
| `ValidationException`, or a FormRequest that fails | `validationErrors` on the form in an action; 422 from a read in a page |
| `abort(404)` in a read | the app's `not-found.tsx`; in an action, the message as `formError` |
| a middleware `abort(429, 'Slow down')` | its own status; an action shows the message as `formError` |
| `Rsc::refuse('Still in use', ['blockers' => $links])` | the message as `formError`; the data as `result.refusal` and `formRefusal`, typed `unknown` through a stub (core 0.53), 409 |
| `HttpResponseException` | its response, as if returned: a redirect the browser follows |
| `back()->withErrors([...])` from an action | 422, each message under its field, as a `ValidationException` |

An action answers as a controller does (0.31). Return `redirect()`,
`to_route()` or `back()` and the browser follows it; `back()` is the page the
form was posted from, and `<Form>` and `useAction` count it as the save
succeeding: `onSuccess` runs and `resetOnSuccess` resets. A `Responsable`, such
as Fortify's `LoginResponse`, is asked what it is, and a `JsonResponse` is its
data, so a Fortify controller can be called and its answer returned:

```php
public function store(LoginRequest $request, AuthenticatedSessionController $fortify): Responsable
{
    return $fortify->store($request);
}
```

From code deeper than the method, throw Laravel's `HttpResponseException`. Any
other response fails loudly. There is no `RscRedirectException` (removed in
0.31): return the redirect.

An action's guards run against the page its form was posted from (0.30), so
`signed` checks the link the visitor followed, and the request the method takes
carries the page's route params - `EmailVerificationRequest` reads
`route('id')` as on Laravel's own route. When the method takes a `Request`,
the guards' request also carries the form's fields (0.31.1), so a limiter keyed
on an input counts per input: Fortify's `throttle:login`, keyed on the email,
is one bucket per email, not one for everyone.

Whatever the backend turns a call down with reaches an action as its message:
`abort(429, 'Slow down')`, a 403, a 404, `Rsc::refuse()` with or without data.
Write the message for the visitor - without one it reads "Refused." - and do
not unwrap it in `onError`: only a real failure gets there, and it is replaced
by the app's generic message on purpose, so a query's SQL never reaches a form.
A read in a page answers the status itself, as above; `fetchQuery` rejects with
the message, `.status` and the refusal's `.refusal`.

**Through a generated stub**, a call resolves with an `ActionResult` (core
0.53), as an action built on `createActionClient()` does. Nothing Laravel
answers throws:

```tsx
const result = await orders.cancel(id)
if (result.redirected) return   // the browser is already on its way
if (result.serverError) toast.error(result.serverError)
```

- The method's value is `result.data`, typed from its return type.
- A refusal (`abort(429, '…')`, a 403, a 404) is `result.serverError`, and
  `<Form>` shows it as `formError`. The status is not passed on.
- A 429 is also the action's own status (core 0.56), with the throttle's
  `Retry-After` (rsc-kit/laravel 0.39), so a CDN can read the limit. Nothing
  to write for `throttle`. A limit you count yourself says its wait in seconds:
  `Rsc::refuse('Too many attempts.', status: 429, retryAfter: RateLimiter::availableIn($key))`.
- A 429 from something in front of the app - a CDN, a proxy, the host's edge -
  reaches the form as "Too many attempts. Try again in 40 seconds.", the wait
  read from `Retry-After` (core 0.55; it was "Something went wrong").
  `formRetryAfter` is that wait in seconds, null when none was sent, for a
  form that draws its own words.
- `Rsc::refuse('Still in use', $data)` adds the data as `result.refusal`
  (`formRefusal` in a form), typed `unknown`: nothing checks it on the way, so
  narrow it - `(formRefusal as Blockers | undefined)?.blockers`. For a message
  alone, `abort()` is enough.
- An input Laravel refused (a `ValidationException`, a FormRequest that fails)
  is `result.validationErrors`, the messages under each field (a nested field
  dot-joined); `<Form>` shows them under their inputs.
- Only a failure rejects: a 500, a renderer that cannot reach Laravel.

Check `serverError` and `redirected` before a success toast or a navigation
after an `await`: a refused write resolves too. There is no
`ActionRefusedError`, `ServerValidationError` to catch or `isRedirected`
(removed in core 0.53).

Refuse with data when the input is fine and the answer is still no, and the
page needs more than a sentence - what is blocking a delete, as links. Do not
encode the blockers into the message, and do not rebuild them from the page's
own list: the refusal knows what is blocking it at the moment of the write.

A status only reaches a person's response when it is decided before anything
is sent. A 404 from a read inside a slot shows `not-found.tsx` where the page
was - the layouts above it stay and the url is unchanged - the response stays
200, and the page ends with a `noindex` tag. An `error.tsx` never sees it, and
nothing should check for it.

An `error.tsx`'s `reset()` asks the server for the page again (the layouts
stay) and shows what it answers, so a "Try again" button recovers once a Laravel
call that failed for a moment succeeds. It is the whole retry: no `refresh()`
beside it and no reload.

A `not-found.tsx` beside a layout answers `notFound()` from every page under it,
inside that layout - the nearest one above the page wins, like `error.tsx` - so
`resources/js/app/(shop)/not-found.tsx` keeps the shop's header on a missing
product. A url no route owns is answered by the root one only. A search engine or
link-preview crawler is answered once the page has finished, so it gets the
real 404. When it must be a 404 for everyone, decide whether the page exists in
`middleware.ts`.

An error no `error.tsx` catches unmounts the page, and the console that said
why is usually gone by the time anyone looks. From core 0.58 the last error a
page threw is kept in the tab's `sessionStorage`, through reloads:
`JSON.parse(sessionStorage.getItem('rsc-kit:error'))` is `{ url, at, error }`,
the stack as text - read it in the tab's inspector after the page went blank.
To send each one to a tracker as it happens, export `onError` from
`resources/js/instrumentation-client.ts`, beside `app/`. The page imports that
file before anything else, so its top level is where Sentry or an analytics
snippet starts, and `onError(error, info)` receives every error React handled
at the root - thrown, caught by an `error.tsx`, or a hydration mismatch it
rendered over - which `window.onerror` and `unhandledrejection` never see.

## Route Middleware

`middleware.ts` names Laravel middleware for its directory and everything
below. It runs on every path, before anything renders, including a page the
build stored:

```ts
// resources/js/app/admin/middleware.ts
export const middleware = ['auth', 'verified', 'can:update,post']
```

They run against the page's request, not the host call's: its url, the
route's parameters, and the visitor's address. So `signed` checks the link the
visitor followed, `throttle:5,1` counts each visitor once per page load, and
`request()` in a middleware is the page. `can:update,post` is handed the
`{post}` the route bound only through an explicit binding, since a page has no
controller signature to bind implicitly from - register
`Route::model('post', Post::class)` (or `Route::bind`) in a service provider.

It fails closed: only a pipeline that reaches the end lets the page render. A
middleware that aborts, redirects or errors refuses it. Never put an access
check in a layout: a navigation skips layouts the browser already holds.

A link the browser prefetches - in view, hovered, touched - runs its
middleware and `rpc()` calls ahead of the click. Since 0.36 that call leaves
the visitor's session as it found it and drops a cookie it queues, so `auth`
and `password.confirm` remember where to come back to only when the visitor
actually goes there. `$request->prefetch()` - Laravel's own question - is true
on it, in a middleware or a function. Ask it before any other side effect a
hover must not cause, like counting a view or sending a mail:

```php
if (! $request->prefetch()) {
    $post->increment('views');
}
```

Draft mode lets an editor see unpublished content on a stored or kept page:
`await (await draftMode()).enable()` from `@rsc-kit/core/draft`, in a
`route.ts` or a `middleware.ts` (a cookie must still be settable; a page
cannot). Check the visitor may see drafts first - it is a switch, not a guard.
For that visitor only, every stored, kept and cached copy is skipped and the
page renders fresh, private, no-store. Laravel is told by
`$request->draft()` (rsc-kit/laravel 0.37), on a function and on the page's
middleware alike:

```php
$query = $request->draft() ? Post::query() : Post::published();
```

Never read the `X-RSC-Draft` header yourself. In production the cookie is
signed with `RSC_SIGNING_SECRET`; without it draft mode stays off.

`auth` sends a guest to `route('login')`, as on any Laravel route, and the
page redirects there. Every page route is named after its path - a parameter
by its own name - unless the app already gave a route that name:
`app/login/page.tsx` is `route('login')`, `app/merchant/onboarding/page.tsx` is
`route('merchant.onboarding')`, `app/orders/[id]/page.tsx` is
`route('orders.id', $id)`; the root page is `route('home')`. A page at the url of a
named route of the app's keeps that route's name. With no login page, say
where guests go in `bootstrap/app.php`, or `auth` fails with "Route [login] not
defined":

```php
->withMiddleware(function (Middleware $middleware): void {
    $middleware->redirectGuestsTo('/login');
})
```

A route name is a path on the current host, so on `merchant.example.test`
`route('merchant.onboarding')` would be `/merchant/onboarding` there - the
subdomain's `merchant/merchant/onboarding`. When a folder only lives on its
subdomain, name it in the plugin (0.38+), next to `hosts`:

```ts
rscKit({ hosts: [new URL(env.APP_URL).host], subdomains: ['merchant'] })
```

Then its pages are routes on the subdomain, without the folder:
`route('merchant.onboarding')` is `https://merchant.example.test/onboarding`.
`example.test/merchant/onboarding` answers 301 to it, and `<Link
href="/merchant/orders">`, `visit()` and `redirect()` go to the subdomain with
no `hostUrl`. `example.test/merchant` is then the subdomain's home, not a page
of the site - put a landing page in its own folder (`app/sell/`).

Laravel asks for a few routes by a fixed name, and a page in a folder never has
it. Tell Laravel the page's name instead: `'verified:merchant.verify-email'` and
`'password.confirm:merchant.confirm-password'` in `middleware.ts`,
`redirectGuestsTo()` for `login`, `redirectUsersTo()` for where `guest` sends
someone signed in. Or let the page declare the name Laravel asks for (0.30):

```tsx
// resources/js/app/email/verify/[id]/[hash]/page.tsx
export const name = 'verification.verify'
```

The page is registered under that name wherever its folder is, so the
verification email and the reset email (`password.reset`) link to the page with
no `routes/web.php` route and no `createUrlUsing()`. A name the app gives a
route at another url fails at boot.

When login lives on the main site instead (a `merchant.` subdomain signing in
there), give the full url:
`redirectGuestsTo(fn () => config('app.url').'/login')`.

A query built from `createActionClient().public().input(schema)` (or a
guarded client's `.use(check)`) takes that schema's input, so a wrong key
fails `tsc`. The standalone `query()` is gone (core 0.52): a read is
`client.query(fn)`. It cannot redirect - a cache library reads
it, nothing navigates - so refuse with `ServerAuthenticationError` (a 401) and
let the cache's error handler send the visitor to sign in.

A JavaScript action receives only what a schema checked (core 0.52):
`.input(schema)` for the caller's input, `.args(schema)` for arguments fixed
with `.bind()`, `.input(formData)` for the posted `FormData` unread. Binding
arguments to an action without `.args()` is refused, so an id a page fixed
cannot reach the handler unchecked.

The engine's server-only entries (`request`, `redirect`, `revalidate`, `cache`,
`section` and the like) are refused in the browser bundle: a build fails, and a
dev load, with "ended up in the browser bundle" and the import chain. The usual
cause is a helper file that a page and a client component both import - split
it, so what calls `redirect()` is only imported by server components. Mark your
own server-only files with `import 'server-only'`; the build honours it.

A page never answers a request the browser marks as an image, script,
stylesheet or font (`Sec-Fetch-Dest`): a dynamic `/[team]` route gets a plain
404 for `/favicon.ico` before its middleware or any `rpc()` runs. A `route.ts`
still answers one, and a navigation gets the page.

## Server Actions

A class under `app/Rsc/Actions/` is a server action, exported to the app as
`classMethod`:

```sh
php artisan make:rsc-action Orders --method=cancel --auth --can=update,Order --revalidate=orders
```

```php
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

```tsx
'use client'
import * as orders from '../../server-actions/orders'

<button onClick={() => orders.cancel(id)}>Cancel</button>
```

- The build writes one `"use server"` module per class (rsc-kit/laravel 0.26,
  @rsc-kit/core 0.41): `Orders::cancel` is `cancel` in
  `server-actions/orders`, `import { cancel }` works too, and a class in a
  folder is a module in the same folder - `Billing/Invoices` is
  `server-actions/billing/invoices`. An invokable class is the default export:
  `import sendInvite from './server-actions/send-invite'`. A method named
  `delete` is still `orders.delete`. There is no `server-actions.generated.ts`
  and no flat `ordersCancel` any more.

- `make:rsc-action` writes the guards the registry reads; do not hand-write
  them from memory. With no `--auth`, `--can` or `--middleware` it writes
  `#[Middleware('auth')]`; `--public` writes `#[PublicAction]` instead. It also rewrites `rsc-host.json`, and a running dev
  server restarts, so the export is importable at once.
- A class you write by hand is picked up when Vite next starts, because
  `vite.config.ts` runs `php artisan rsc:host-manifest`.
- `Rsc::revalidate('orders')` names a region that changed: an
  `orders.section.tsx`, a slot, `'page'` or `'all'`. The re-rendered region
  comes back with the action's answer. A name the calling page does not show
  is skipped. A page shows the sections beside it, then the ones beside its
  layouts, nearest first - so what every tab shares, a header or a status,
  lives in a section next to the layout and is refreshed by name from any
  page under it. Give it its own `<Suspense>` when it reads `params`, pass
  `params` through, and mark the active tab with `usePathname()`, not a
  refresh.
- A redirect from an action keeps the layouts as they were, like a link -
  right for save-then-list. When the action changed what a layout reads (a
  team switch, a sign-in, a count in the sidebar), call
  `Rsc::revalidate('all')` before the redirect, so the destination comes back
  whole, layouts included (`revalidate('all') before` the `redirect()` in a
  JS action). Without it the page is new and the sidebar stale until a reload.
- A call to a generated stub that was redirected (a returned `redirect()`,
  or a guard sending an expired session to `/login`) resolves with
  `{ redirected }`: check `result.redirected` before reading `result.data`,
  and before any success toast after an `await` of a void stub. `<Form>` and `useAction` already skip
  `onSuccess` for it - except a redirect back to the page the action was
  called from (`back()`, Fortify's 2FA enable), which is the save succeeding:
  `onSuccess` runs and `resetOnSuccess` resets (core 0.45). `tsc` does not see an action result read as text
  (`` `/t/${result}` `` goes to `/t/[object Object]` - read `result.data`): the project's oxlint runs
  `typescript/restrict-template-expressions`, `no-base-to-string` and
  `restrict-plus-operands` with `--type-aware`.
- An action can log someone in: `Auth::login()` (or any `Cookie::queue`)
  sets the session cookie on the action's answer, and the renderer puts it
  on the page's response. Redirect after it as usual. A callable read inside
  a page cannot - its response headers have gone - so cookies are set from
  actions.
- Saying a save worked, when the visitor stays on the page: return the
  message and let the form show it. Declare the method `: string`, return
  `__('Password updated.')`, and write
  `<Form action={password.update} onSuccess={(result) => toast.success(result.data)}>`.
  `<Form>`'s `onSuccess` gets the action's result, `result.data` typed from the
  method once `if (result.redirected) return` has ruled out a redirect back to
  the page - a success with no data; before it, data is `string | undefined`
  (0.55). useAction's gets the data itself.
  Nothing is flashed and nothing renders for it, so a page the router kept
  never toasts twice. Call `Rsc::revalidate()` first when the save changed
  what the page shows. Do not flash and `back()` for this.
- A message for the next page, when the action redirects somewhere else, so
  the form is gone (or Fortify answered): flash it as on any Laravel route,
  `return back()->with('status', 'Profile updated.')`.
  The flash lasts the whole render the redirect leads to (0.31), so every read
  in it finds it, and a reload does not show it again. Read it in the page with
  an rpc - `public function status(): ?string { return session('status'); }`
  - in its own `<Suspense>` slot, as any read of the visitor. A toast fired
  from an effect fires again when the router shows a page it kept, so remember
  the messages already shown. There is no `Rsc::flash` (removed in 0.31), and
  `useFlash` from `@rsc-kit/core/useFlash` shows only what a JavaScript
  action's `flash()` leaves; Laravel's flash never reaches it.
- A change that did not come from the tab - a webhook, a job, another user -
  is `Rsc::changed()`, below.

### Actions run behind the page's middleware

From core 0.58 an action is posted to the url of the page it was called from,
and a query is asked of that url (`GET /orders?_rsc_query=...`). So the page's
`middleware.ts` runs before the action, and whatever guards that url in front
of the app - a proxy rule, Cloudflare Access - guards the action too.

- In a build a page answers only the actions and queries its own files import
  - the page, its layouts, and the components they import - export by export:
  `import { cancel } from '../../server-actions/orders'` answers `cancel`, not
  the `refund` beside it; `import * as orders` answers all of them. Any other
  id is a 404, the same as an id that does not exist. In development every
  page answers every action, and the dev server warns where a build will 404.
- So an action is as open as the most open page that imports it. Keep its own
  `#[Middleware]` or `#[Authorize]` as well as the page's `middleware.ts`.
  They are two host calls, so a Laravel guard on both is asked twice. (A
  JavaScript middleware and action share one request: a lookup wrapped in
  `cache()` from `@rsc-kit/core/cache` runs once across both.)
- With Laravel in front, a page url the app also routes for POST - Fortify's
  `/login`, `/register`, `/forgot-password`, `/two-factor-challenge`,
  `/user/confirm-password` - sent the action to the app's controller. Use
  rsc-kit/laravel 0.39.3 or newer with core 0.58: it hands a POST marked as an
  action to the page, and every other POST still reaches the app's route.
- An answer the app did not give reloads the page once instead of failing the
  call: a sign-in redirect, 401 or 403 from something in front of the app
  (Cloudflare Access, nginx `auth_request`, basic auth), or the 404 a tab left
  open across a deploy gets for an action id the new build lacks. The app's
  own answers carry `X-RSC-Answered`, which is how the browser tells them
  apart. Nothing to handle in code. A reload loses what was typed, so a `<Form warnUnsaved>` asks first.

### Every action says who may call it

An action is a public endpoint whatever page shows its button: anyone can post
to it without the page. From rsc-kit/laravel 0.38 and core 0.52 each one is
**guarded** - a `#[Middleware]` or `#[Authorize]` on the class or the method,
still applying after any `#[WithoutMiddleware]` - or **public**, saying so:

```php
use RscKit\PublicAction;

class Newsletter
{
    #[PublicAction]
    public function join(JoinNewsletter $request): string
    {
        // ...
    }
}
```

- `php artisan rsc:host-manifest` (which Vite runs) and `rsc:cache` fail on an
  action that says neither, or both, and name it. At runtime one answers 404,
  as a name nobody registered. There is no opt-out: a method that was never
  meant to be called from the browser goes on a class outside
  `app/Rsc/Actions`.
- `#[PublicAction]` is said where the action is written: a parent's does not
  reach a child class, so an inherited helper on a guarded class stays guarded.
- An action's parameters must be checked: a FormRequest, a model, a backed
  enum, a scalar type, a service, or a plain `Request` read by hand. No type,
  `mixed`, `array` or `object` fails the manifest - an array comes through a
  FormRequest's rules.
- `rpc()` functions have no standing: the renderer calls them with the shared
  secret, never a browser.
- What a guard finds, it hands to the action: a request attribute its
  middleware sets reaches the method and a FormRequest's `authorize()`, so the
  action does not look it up again (rsc-kit/laravel 0.38.1). The guards run
  on the page's request, so `$request->route('team')` there is the page's
  `[team]`. Each call starts with no attributes.

  ```php
  // the 'finds-team' middleware
  $request->attributes->set('team', $request->user()->teams()->findOrFail($request->route('team')));

  #[Middleware(['auth', 'finds-team'])]
  public function rename(RenameTeamRequest $request): void
  {
      $request->attributes->get('team')->update($request->validated());
  }
  ```
- A JavaScript action in the same app follows the same rule:
  `createActionClient().use(check)` or `.public()`. The build prints the public
  ones on every run, and `createTestApp().anonymous()` lists what a visitor
  with no session gets past - assert it is empty
  (`expect((await app.anonymous()).passed).toEqual([])`).

## Refreshing on Outside Changes

`Rsc::revalidate()` answers the tab that ran the action. For a change made
anywhere else - a webhook, a queued job, a listener, another user - a
section names what it depends on, and PHP says when that changed. Every
open tab showing it refreshes, with nothing polling and no client code.

```tsx
// resources/js/app/t/[team]/repos.section.tsx
import { section } from '@rsc-kit/core/section'

async function ReposList({ params }) {
  const { team } = await params
  const repos = await rpc('Repos.list', team)

  return <ul>{repos.map((r) => <li key={r.id}>{r.name}</li>)}</ul>
}

// Named, then exported: an editor offers an import by the name a default
// export has, and `export default section(...)` has none.
// The name is the file's - repos.section.tsx is section('repos').
// Always name it after its file, or the build fails.
const Repos = section('repos', ReposList, {
  refreshOn: ({ params }) => [`team:${params.team}:repos`],
})

export default Repos
```

```php
// a webhook controller, a job's handle(), a listener
Rsc::changed("team:{$team->id}:repos");
```

- `refreshOn` is a list of names, or a function of the page's `params` and
  `searchParams` - given to it already awaited, so
  `({ params }) => [\`team:${params.team}:repos\`]` is right. It runs per
  request, so `cookies()` works: a name for the signed-in user is fine.
- A name is a signal, not data or a permission. A refresh renders for its
  own visitor, through their session, guards and rpc() calls, so per-user
  data stays per user: a chat's `conversation:{id}` refreshes both people's
  tabs, and each sees their own view. A tab can only listen for names its
  page rendered with. Use ids in names - never emails or anything secret. A page can `export const refreshOn` too; a change
  refreshes the page.
- A signed name lasts a day: an open tab then renders its regions again as its
  visitor and gets fresh names, so someone removed from a team stops hearing.
  A page or section that ends in `notFound()` hands out no names - but only
  its own `notFound()`. Look the record up before naming it, in `refreshOn` or
  the page itself, never only in a child component:
  `build:${params.build}` for a build another team owns is a name to watch it by.
- A page's own `refreshOn` is typed from its url schema, so `params` arrive
  parsed - no casts:

  ```tsx
  import type { PageRefreshOn } from '@rsc-kit/core/section'

  export const params = z.object({ team: z.string() })
  export const refreshOn: PageRefreshOn<typeof params> = ({ params }) => [`team:${params.team}`]
  ```

  Without a schema, name the route's pattern - `PageRefreshOn<'/t/[team]'>` -
  and each param is a string; a misspelt one fails the typecheck.
  `export const`, `export function` and a list - `export { refreshOn } from
  './names'` - all count. `export * from` does not: name it in a list.
- A change made straight in the database - `psql`, a migration, an admin tool,
  another app - says nothing, because nothing watches a table: open tabs stay
  stale until refreshed (a reload reads fresh; the data is not wrong). Make the
  writer call `Rsc::changed()` after the commit, or, for writes that never pass
  through PHP, a trigger on the data table that upserts the `rsc_versions` row
  in the same transaction - and `pg_notify('rsc_versions', '')` on Postgres, so
  tabs hear at once. `usePolling` only where nothing can say it.
- Name what the data is, not where it shows: `team:{id}:repos`,
  `deploy:{id}`, `order:{id}`. Two sections on the same name both refresh.
- A change to a child is a change to its parent's list. Say both where the
  write happens - `Rsc::changed("app:{$app->id}", "team:{$app->team_id}:apps")`
  - and let each region name only what it shows. Never make a list watch a
  name per row: it misses a row added after it rendered.
- Call `Rsc::changed()` after the write is committed - in a transaction,
  `DB::afterCommit(fn () => Rsc::changed(...))` - or a tab can refresh
  before the data is there to read.
- Inside an action, keep `Rsc::revalidate()` for the caller's own tab and add
  `Rsc::changed()` for everyone else's.
- `shared: true` on a section that is the same for everyone allowed to see
  the page: tabs refreshing because of the same change get one render. The
  shared render runs as nobody: its `rpc()` calls carry no cookie, so
  auth()->user() is null in a shared section, and one that reads `cookies()`
  or `headers()` is not shared - each tab renders its own. Never on anything
  per visitor.
- Versions live in the cache by default: use a store every server shares
  (Redis, database), set with `RSC_VERSIONS_STORE` when it is not the
  default. The renderer asks PHP which moved every couple of seconds while
  any tab is watching.
- Keep the cache default. Watching costs one small PHP request about every
  two seconds per renderer process, for all its tabs - not per tab - and
  Laravel stays the only thing that talks to its database.
- `RSC_VERSIONS=database` (publish `rsc-migrations`, migrate) is for pruning
  versions on a schedule, or for writers outside Laravel. Laravel still
  answers the renderer from the table.
- For instant updates, use broadcasting, not the database: with Laravel's
  broadcasting set up (Reverb, Pusher, Soketi), set `RSC_BROADCAST=true`, and
  give the renderer `RSC_BROADCAST_URL` and `RSC_BROADCAST_KEY`. Each
  `Rsc::changed()` announces a change (no names on the channel), the
  renderer asks Laravel at once, and otherwise asks only every 30 seconds.
- Do not have the renderer read Laravel's database: it would need the
  credentials, a driver and the table's layout.
- With `RSC_VERSIONS=database`, schedule `rsc:prune-versions` daily: a row
  is kept for every name that ever changed. Deleting is always safe (a
  version is a time and never repeats). Cache keys expire on their own
  after `RSC_VERSIONS_KEEP_DAYS` (30).
- In development the browser console lists what each region watches. A
  region missing there rendered no names; the renderer's log says why - a
  `refreshOn` that gave no names at all is said too, usually a param read
  under the wrong name.
  Hidden tabs stop watching and catch up when shown.

## Forms

```tsx
'use client'
import { Form } from '@rsc-kit/core/form'
import * as orders from '../../server-actions/orders'

export function NewOrder() {
  return (
    <Form action={orders.create}>
      {({ pending, error, formError }) => (
        <>
          <input name="title" />
          {error('title') && <p>{error('title')}</p>}
          {formError && <p role="alert">{formError}</p>}
          <button disabled={pending}>Create</button>
        </>
      )}
    </Form>
  )
}
```

- `error('field')` is the field's message, and its names are checked: they are
  read off the stub's typed parameter (the PHP signature, already in
  `rsc-host.json`), so `error('titel')` fails `tsc`. Nested paths work
  (`address.city`, `items.0.sku`). Open when the action says nothing. A
  component below the form types its prop with `FieldNamesOf<typeof action>`
  from `@rsc-kit/core/form`. A wrapper you write around a stub (a function of a
  `FormData`) declares its fields on its parameter, `(form: FormFields<'id' |
  'name'>)`, and `error()` closes to them. A team-scoped action,
  `func(ctx, team, in)`, is a form's action once the team is bound:
  `const create = stub.bind(null, team)` (a `const`; bound inline the names are
  lost), because a form fills the struct parameter after whatever was bound. A
  stub whose parameters are all plain strings has no struct to fill - wrap it. A
  form that posts nothing names its fields on the form, `<Form fields={['size']}>`. `formError` is a refusal that is
  not about a field. `formRefusal` is the data a refusal carried, typed from the
  form's action when it was built on `createActionClient().refusal(schema)` -
  no cast.
- A search box is a GET form whose `action` is a url, `<Form action="/domains">`.
  When that is the page on screen, a search on the page it is on keeps the page
  up, old results and all, until the new ones land, and `pending` is true until
  they have - no shell, no skeleton. Do not wrap it in your own state or a
  Suspense `key`. To draw a skeleton where the results are, style them from the
  form's `data-pending` attribute. A `<Link>` to the same path with another
  query is still a page of its own.
- `optimistic={(data) => addOptimistic(data)}` pairs with React's
  `useOptimistic`; a failure takes it back.
- `resetOnSuccess` is on by default.
- An edit form that loses work when someone leaves: `<Form warnUnsaved>` (core
  0.57), in a server component too. It asks before a `<Link>`, a reload or a
  closed tab, and stops once the form is saved. A string is the question a
  link asks. Back does not ask: the page is held with what was typed. Do not
  write a `beforeunload` listener. For the app's own dialog put
  `<UnsavedChanges>{({ open, stay, leave }) => ...}</UnsavedChanges>` from
  `@rsc-kit/core/unsaved-changes` inside the form instead of the flag; give it
  `when={...}` for an editor that is not a `<Form>`. A button that leaves - a
  sign-out, a team switch - goes through `askToLeave(() => ...)` from there.
- Posted before its JavaScript loads, or with it off (core 0.55), a refused
  form comes back with what was typed - text only, never a field whose name
  contains `password`, as Laravel's `withInput()` - a refusal not about a
  field is `formError`, and an accepted post sets `succeeded`. What was typed
  is in `data`: an uncontrolled input takes it as `defaultValue={data.email}`,
  and one bound with `field()` gets it without asking.
- On `<Form action={register} precognitive>` (core 0.47), a field is checked
  with Laravel when it is left having changed: Precognition. Without the prop
  the server hears from the form only on submit and `validate()`; a `schema`
  still checks on blur, in the browser. An action whose first parameter is a
  `FormRequest` runs its `authorize()` and `rules()` for that field only, the
  method is never called, and the message lands on `error()`. A check passes
  the action's guards as a submit does, so a `throttle` counts it; the request
  is precognitive while they run (0.33), so let checks through in the limiter:
  `RateLimiter::for('register', fn (Request $request) => $request->isPrecognitive() ? Limit::none() : Limit::perMinute(5)->by($request->ip()));`
  Do not drop the guard for checks - an unthrottled check is a way to probe
  `unique:users,email`. Keep validation
  in the form request - rules written inside the method can only be checked by
  running it, so that action is never asked. A rule that must skip a check
  (a slow lookup) can read `$this->isPrecognitive()`. For a wizard's step or
  any other moment, the render prop and `useForm()` have
  `validate('email', 'name')` (resolves `true` on a pass; none = every field,
  `items.*.sku` for one segment), `validating` and `valid('email')`:
  `onClick={async () => (await validate('email')) && setStep(2)}`. Keep every
  step's fields in the form (hidden, not unmounted) so the last submit sends
  them. There is no `usePrecognition` and no `laravel-precognition` package.
- `values` in the render prop is what the form would post now - for a
  counter, a preview: `{String(values?.body ?? '').length} / 280`. It is `null`
  until the form is in the page and nothing in it is checked.
- `precognitive={['email']}` (core 0.59) asks Laravel only about the fields it
  lists, as they are left - the `unique:users,email` no browser can know - and
  the rest wait for the submit. It takes the names `error()` does; an empty
  list asks about nothing. `validateInBrowser('name', 'email')` checks the
  form's schema alone and never asks the server, whatever `precognitive` says:
  a wizard step whose server checks can wait for the submit is
  `onClick={async () => (await validateInBrowser('name')) && setStep(2)}`.
- A `FormRequest` with a `schema()` (0.34, Laravel 13.43+) is checked in the
  browser with no `schema` prop and no round trip: `<Form action={store}>`
  checks on blur and submit, and the messages are Laravel's own - rendered at
  `rsc:host-manifest` with the request's `messages()`, `attributes()` and
  translations. Write the rules from it, adding what JSON Schema cannot say:
  ```php
  public function schema(): Type
  {
      return JsonSchema::object(fn ($s) => [
          'email' => $s->string()->format('email')->max(255)->required(),
          'plan' => $s->string()->enum(['free', 'pro'])->required(),
      ]);
  }

  public function rules(): array
  {
      return Rsc::rules($this->schema(), ['email' => ['unique:users']]);
  }
  ```
  Use `Rsc::rules()`, not `[...JsonSchema::rules($schema), 'email' => [...]]` -
  a key written after the spread replaces that field's rules. The extras are
  the server's alone. Do not also write a zod schema for the same form. A blank
  optional field is not posted. A `FormRequest` with only `rules()` is not
  checked in the browser.
- Spam on a public form (contact, sign-up, newsletter) is `<Honeypot />` from
  `@rsc-kit/core/honeypot` inside the form (0.42+). A post with its hidden
  field filled is answered as a success and dropped in the renderer, so the
  action class is never called; otherwise the field is stripped, and the
  method's `FormRequest` never sees it. The field is `homepage`;
  `<Honeypot name="website" />` renames it. Do not add a hidden input and check
  it in PHP. Put `#[Middleware('throttle:5,1')]` on the action class as well -
  a honeypot only stops the crudest bots.
- From a button rather than a form, use `useAction` from
  `@rsc-kit/core/useAction`: `execute`, `isPending`, `onSuccess`, `onError`
  and an `optimistic` option. It takes a generated stub as it is (core 0.45),
  and `onSuccess` gets what the PHP method returned (the result's `data`):
  `useAction(verification.send)`, with `{ onSuccess }` as its second argument.
- A form with nothing to show - a sign-out button - can be a plain `<form>`
  (core 0.45.3): `<form action={session.destroy}>` typechecks, and a redirect
  the action returns is followed. Use `<Form>` when the form shows errors.
- No CSRF token, no `@csrf`, no `csrf_token()` in an `rpc()` call. A form, an
  action and Laravel 13 itself accept a same-origin post by the browser's
  `Sec-Fetch-Site` header. A `POST`, `PUT`, `PATCH` or `DELETE` to a
  `route.ts` that a browser sends from another site is answered 403 before the
  handler runs; a webhook or a server sends neither header and is never
  refused. Another origin that should post is named with
  `rscKit({ trustedOrigins: ['https://admin.example.com'] })`. A `route.ts`
  that any site posts to from the browser - an embedded widget whose allowed
  sites are rows in your database - says `export const crossOrigin = true`
  (0.39+). Another site's request then reaches it **without the visitor's
  cookies**, so `auth()->user()` is null behind it: authenticate with a key the
  caller sends, check `Origin` yourself, and export `OPTIONS` for the preflight.
  An api Laravel answers itself (`routes/api.php`) never meets this guard.

## Admin Panels

`@rsc-kit/press` builds an admin panel from resources, and a theme draws it:
`shadcn` from `@rsc-kit/press/shadcn` (sidebar, data table, forms, dialogs).
There is no `@rsc-kit/admin` any more - do not import it. It needs Tailwind v4
and shadcn, and the app's stylesheet imports the theme after them:
`@import "@rsc-kit/press/shadcn.css";` - without it the panel is unstyled. The
panel runs in the renderer; Laravel keeps the data, the rules and who may see
it.

```ts
// resources/js/admin/resources/products.ts
import { defineResource, type DataSource } from '@rsc-kit/press'
import * as z from 'zod'

const form = z.object({ name: z.string().min(2), sku: z.string(), price: z.number().min(0) })
type Product = { id: number; name: string; sku: string; price: number }

const source: DataSource<Product, z.infer<typeof form>> = {
  list: (query) => rpc<{ rows: Product[]; total: number }>('Products.list', query),
  find: (id) => rpc<Product | null>('Products.find', Number(id)),
  create: (values) => rpc<Product>('Products.create', values),
  update: (id, values) => rpc<Product>('Products.update', { ...values, id: Number(id) }),
  delete: (id) => rpc('Products.delete', Number(id)),
}

export const products = defineResource<Product>()({
  name: 'products', key: 'id', title: 'name', source, form,
  table: (col) => [col.text('name').searchable().sortable(), col.text('sku'), col.money('price').sortable()],
})
```

```php
// app/Rsc/Products.php
public function update(UpdateProduct $request): Product
{
    $product = Product::findOrFail($request->integer('id'));
    $product->update($request->validated());

    return $product;
}
```

- The form is any Standard Schema - zod, valibot, ArkType. Its fields are read
  from the schema's Standard JSON Schema; one without it lists them in
  `fields`. A number field arrives as a number: write `z.number()`, not
  z.coerce.number().
- Checked in the browser first: the schema's constraints become `required`,
  `min`, `maxLength`, `pattern` and so on, with the message in shadcn's
  `FieldError`. The schema then runs on the server, and Laravel's FormRequest
  after it. Laravel's answer is the one that counts: a rule the schema cannot
  know (`Rule::unique('products', 'sku')->ignore($this->integer('id'))`)
  comes back as a 422, and its messages land under the same fields. Nothing to
  catch - let the `rpc()` call throw.
- With FormRequests already written, skip the schema: give the resource the
  generated actions instead of `form` (never both), and the source keeps only
  `list`, `find` and `delete`. The create form is drawn from `store`'s
  FormRequest, the edit form from `update`'s, and `fields` names their fields
  (typechecked) to add what rules cannot say, such as a relation. `update` takes
  the key after the request, and the key is the FormRequest's route parameter
  under that name, so `Rule::unique('products')->ignore($this->route('product'))`
  keeps the record's own value and `Route::model()` binds it (rsc-kit/laravel
  0.19, @rsc-kit/press 0.30.51). An `update` taking the request alone is refused
  at startup:

```ts
import { store, update } from '../../server-actions/products'

export const products = defineResource<Product>()({
  name: 'products', key: 'id', title: 'name',
  source: { list, find, delete: remove },
  actions: { create: store, update },
  fields: { category_id: { relation: 'categories' } },
  table: (col) => [col.text('name'), col.money('price')],
})
```

```php
// app/Rsc/Actions/Products.php
public function update(UpdateProductRequest $request, string $product): Product
{
    return tap(Product::findOrFail($product))->update($request->validated());
}
```

- `list` is told `{ q, sort, dir, page, cursor, perPage, filters }`. Allowlist
  `sort` before it reaches `orderBy`. A resource with `mode: 'client'` is listed
  once with `perPage: null` and must return every row; the browser searches,
  sorts and pages. `find` answering `null` is a 404.
- A list answers `{ rows, total }` for numbered pages, or `{ rows, next, prev }`
  to page by cursor, with Previous and Next and no count. Each resource chooses.
  For a table too big to count, `cursorPaginate` - the result is typed as it
  encodes, its rows unknown:

```ts
list: async (query) => {
  const page = await rpc('Orders.list', query)

  return { rows: page.data as Order[], next: page.next_cursor, prev: page.prev_cursor }
},
```

```php
public function list(array $query): CursorPaginator
{
    return Order::latest('id')->cursorPaginate($query['perPage'], cursor: $query['cursor'] ?? null);
}
```

  `paginate()` maps as `{ rows: page.data as Order[], total: page.total }`.
- Every call's last argument is the context `{ tenant }`, null without tenancy.
  Pass `tenant.id` on to the PHP side; do not trust a team id from the form.
- `authorize: () => rpc<boolean>('Admin.allowed')` runs on every page and on
  every save, delete and team switch, because the panel's actions are reachable
  without its pages. A refusal is a 404. Laravel middleware names in the same
  `middleware.ts` run first, but they guard pages only, so the panel still needs
  `authorize`.
- `tenancy: { tenants, current, switch }` adds a team switcher. `current` reads
  the session, the panel refuses one that is not in `tenants()`, and `switch`
  runs in an action, so `rpc('Teams.switch', id)` may write the session.
- The panel is `definePanel` from `@rsc-kit/press/admin`, with the theme:

```ts
// resources/js/admin/panel.ts
import { definePanel } from '@rsc-kit/press/admin'
import { shadcn } from '@rsc-kit/press/shadcn'

export const panel = definePanel({
  path: '/admin',
  theme: shadcn,                       // { ...shadcn, Dashboard: Mine } replaces one page
  resources: [products],
  authorize: () => rpc<boolean>('Admin.allowed'),
})
```

- Mount it with seven files under `resources/js/app/admin/`
  (`resourceParams`, `recordParams` and `listSearch` come from
  `@rsc-kit/press/admin`). The section must
  be named `admin-table.section.tsx`, because a delete refreshes it by that name:

```
middleware.ts                      export const middleware = ['auth']
                                   export default panel.middleware
layout.tsx                         export default panel.Layout
page.tsx                           export default panel.Dashboard
[resource]/page.tsx                export const params = resourceParams
                                   export const searchParams = listSearch
                                   export const generateStaticParams = panel.staticParams
                                   export default panel.Index
[resource]/admin-table.section.tsx export default panel.Table
[resource]/new/page.tsx            export const params = resourceParams
                                   export default panel.Create
[resource]/[id]/page.tsx           export const params = recordParams
                                   export default panel.Edit
```

- `generateStaticParams = panel.staticParams` (press 0.62) lets the build store
  each resource's list with its heading drawn: the heading comes from the
  resource definition, and only the rows, New and the actions wait for the
  visitor. Without it the list is still correct, rendered on each visit.
- The header has a Light / Dark / System menu, System by default. The root
  layout's `<html>` needs `suppressHydrationWarning`, because the theme is set
  before React hydrates.
- Saves and deletes say so in a toast on the page the visitor lands on.
- A belongsTo is `fields: { categoryId: { relation: 'categories' } }`: a select
  of the categories resource's rows, its key saved and its title shown, and
  `col.relation('categoryId', 'categories')` shows the title in the table. The
  choices are that resource's `list` with `perPage: null`, as the visitor, so
  relate to a resource with a select's worth of rows. The posted id is checked
  with that resource's `find` before the save, so the PHP side gets an id the
  visitor can see; still scope it to the tenant there.
- `col.money('price').currency('EUR')` and a date column are written in the
  resource's `locale` (`en` and `USD` unless said); `.locale('en-GB')` on a
  column overrides it.
- `fields: { password: { writeOnly: true } }` is never sent to the edit form:
  an edit shows it empty, and leaving it empty keeps what is stored, because
  `update` is not given the field. Write `update` to change only what it is
  given; never hash an absent value. Inside a block the same holds: each block
  posts back `name.i.from`, where it stood in the record, and a block saved
  with it empty keeps what that block had.
- A save that wrote and then failed (committed, then reading the row back
  threw) throws `new WrittenError(message)` from `@rsc-kit/press`: the files it
  uploaded are kept, where any other throw takes them back.
- For a big table the source may add `findMany(ids, context)`, asked for the
  rows a page's `col.relation()` names instead of `list` with every row, and
  `count(context)` for the dashboard's card. `findMany` must scope as `list`
  does - only rows this visitor, in this tenant, could list - leaving out a key
  that is not theirs.
- An enum's options read humanized (`in_stock` is "In stock") and save as they
  are; `options: [{ value: 'active', label: 'Live' }]` labels them yourself.
- Rows can be ticked for the panel's own Delete and the resource's
  `bulkActions: [{ name: 'publish', label: 'Publish', run: (rows, context) =>
  rpc('Products.publish', rows.map((row) => row.id), context.tenant?.id) }]`.
  `run` gets rows found as the visitor, after `authorize`; `destructive: true`
  asks first.
- A plugin (`definePlugin`) adds resources and an `onChange` that runs after a
  write and never fails it. Publish one with `@rsc-kit/press` as a peer and the
  `rsc-kit-admin-plugin` keyword.

## Forms, Pages and Uploads

The rest of `@rsc-kit/press`, drawn by the same theme.

**A form** (contact, sign-up, an edit page, an admin resource's form) is a
blueprint: `defineBlueprint` from `@rsc-kit/press/forms` (0.30.52; it was
`defineForm`, which is gone), placed as `<contact.Form />` in a page that stays
static - no `connection()`, no Suspense for it. `php artisan make:rsc-action
Contact --method=send --form` writes it whole: `App\Http\Requests\SendContact`,
`app/Rsc/Actions/Contact.php` with `send(SendContact $request)`, and this file
(`bunx rsc-kit make:form Contact.send` writes the file alone):

```ts
// resources/js/forms/contact.ts
import { defineBlueprint } from '@rsc-kit/press/forms'
import { shadcn } from '@rsc-kit/press/shadcn'
import { send } from '../server-actions/contact'

export const contact = defineBlueprint({
  name: 'contact',
  actions: { create: send },
  fields: { message: { type: 'textarea' } },
  theme: shadcn,
  done: 'Thanks - we will be in touch.',  // or redirect: '/thanks', never both
})
```

A page can thank its visitors in its own words: `<signup.Form done="You're on
the list!" />` replaces the blueprint's `done` on that page alone (press 0.62).
It is refused on a blueprint with `redirect`.

Which page a form was sent from: the action reads it as its Referer -
`url()->previous()`, or `$request->headers->get('referer')` on the
`FormRequest` - the page's full url, query included, with or without
JavaScript. A contact form on many pages stores it beside the message. Do not
add a hidden field for it. (A schema blueprint's `handle` reads the same page
as `url()` from `@rsc-kit/core/request`.)

- `actions` is `{ create, update }`, either or both, each the generated
  action, never a string (`'Contact.send'` throws).
  So the class is in `app/Rsc/Actions`: one in `app/Rsc` is rpc only and has
  no generated action.
- No zod schema and no `handle`: the fields and the browser's checks come from
  the `FormRequest` on `Contact::send`, read at build time, and its 422 lands
  under the same fields, uncaught. Do not repeat the rules in TypeScript.
- `rules()` gives `required`, the types, `email`, `url`, `date`, `min`, `max`,
  `size`, `between` and `in` or `Rule::in()`; anything else, such as `regex`
  or `Rule::enum()`, stays the server's check alone.
- A file field needs `form` and `handle`, as does a check in TypeScript first:
  keep a schema, and `handle: (values) => send(values)`.
- With `update`, `<profile.Form id={user.id} values={user} />` edits that
  record: `update(UpdateProfile $request, string $user)` gets the key after the
  request. The key comes back from the browser, so `authorize()` must check
  the visitor may change that record. Only the form's fields of `values` reach
  the page.
- The same blueprint is an admin resource's form: `defineResource({ ...,
  form: profile })`, saving with its actions; the source then needs only
  `list`, `find` and `delete`.
- A field can depend on another: `fields: { company: { visible: { when:
  'topic', is: 'sales' } } }` shows it only while topic is sales (`not` turns it
  round), and `fields: { slug: { from: { field: 'name' } } }` fills a slug as
  the name is typed, until it is edited. A hidden field is not sent. A
  `required_if:topic,sales` rule is read as `visible`, required when shown
  (rsc-kit/laravel 0.20) - so write the rule, not the override.
- `disabled` and `required` take the same conditions (press 0.58):
  `aggregation: { disabled: { when: 'window', not: 'raw' } }` greys it out
  (not sent; an edited record keeps its value), and
  `due_date: { required: { when: 'collection', is: 'send_invoice' } }` asks for
  it while it holds - keep that field optional in the schema. `all: [...]` and
  `any: [...]` combine and nest, and an option can carry its own `visible`.
  `{ editing: true }` holds while a record is edited, and `{ fact: 'mode', is:
  'test' }` reads the blueprint's `facts: async () => ({ ... })` (a panel has
  its own, asked with the tenant): decided on the server before the form
  reaches the browser, so the facts are never sent. In a page block, `when`
  and `from` name a field of the same block, and each block reads its own -
  in the browser and on save.
- Every form carries a hidden `homepage` field as a bot trap: filled in, the
  submission is answered as a success and dropped, and nothing is called.
  So no field may be named `homepage`. It is not a CAPTCHA - add
  `throttle` to a form worth attacking. Every host call carries the visitor's
  address (`X-Rsc-Client-Ip`), so `$request->ip()` and a throttle are per
  visitor; behind a load balancer set `RSC_TRUST_FORWARDED=1` on the renderer.
  It carries their browser too (`X-Rsc-Client-User-Agent`, rsc-kit 0.35+), so
  `$request->userAgent()` in a host call is the visitor's, not the renderer's
  runtime: log it, or list signed-in devices, as on any request.

**Pages an editor builds** are `definePages` from `@rsc-kit/press/pages`, made
of `defineBlock` blocks (a schema and a server component each) and served by
one catch-all:

```
resources/js/app/[...path]/page.tsx       <site.Page params={params} />, generateMetadata = site.generateMetadata
resources/js/app/[...path]/middleware.ts  export default site.middleware
```

- `site.middleware` is required: without it a draft or a typo answers 200
  under the page's shell instead of 404.
- Add `site.resource` to `definePanel`'s resources. The source's rows are
  `{ id, title, slug, description?, published, blocks }` with `blocks` a JSON
  column; its `list` is asked for `filters: { slug }` and must honour it -
  filter the column in PHP.
- A looked-up page is kept with `cache()` for 60 seconds. A save in the panel
  calls `changed('press:pages')`; a write straight to the database shows on
  expiry, or at once after `Rsc::changed('press:pages')`.

**A page's own fields** (press 0.64), all optional on `definePages`:

```ts
export const site = definePages({
  blocks,
  source,
  schema: z.object({
    kind: z.enum(['page', 'post']).default('page'),
    publishAt: z.iso.datetime({ local: true }).optional(),
  }),
  table: (col) => [col.badge('kind'), col.date('publishAt').sortable()],
  filters: ['kind'],
  duplicate: { except: ['publishAt'] },
  metadata: (page, metadata) => ({ ...metadata, openGraph: { title: page.title } }),
  live: (page) => page.published && (!page.publishAt || new Date(page.publishAt) <= new Date()),
})
```

- `schema` adds columns of the app's own to the form (a name press uses
  throws); `fields` says what the schema cannot, `table` and `filters` show
  them in the panel's list. Add the columns to the pages table yourself.
- `live: (page)` decides whether a visitor is served the page (default
  `page.published`), checked on every visit after the cache. A sitemap, menu
  or index filters with `site.live`, never `published`.
- Nothing is saved when a publish date passes: schedule a job at the date
  that calls `Rsc::changed('press:pages')`, which purges the stored copy and
  a CDN's through `Cache-Tag`.
- **Duplicate** is on the pages table; a copy drops the slug and Published,
  `duplicate.except` adds your own fields, and a copy saved with no slug is
  refused.
- **A blog** is pages under `blog/` with the `kind` field, in the same
  `definePages` - never a second one, whose Preview and sitemap urls would
  miss the prefix. The archive is `resources/js/app/blog/page.tsx`, and it
  leaves out scheduled posts in its own query (`where publish_at <= now()`),
  not by filtering a page of results afterwards, which leaves the page short.

**A resource's form** (press 0.58), beyond plain fields:

- Picking several: `tags: z.array(z.enum(['new', 'sale', 'gift']))` is a
  select of several saved as the array (`[]` when none - add `.min(1)` to ask
  for one), and `categoryIds: z.array(z.number().int())` with
  `{ relation: 'categories' }` picks several rows, each checked as one pick is.
- Rows: `items: z.array(z.object({ ... }))` is a list the editor adds to,
  orders and removes from; `fields: { items: { fields: { ... } } }` says what a
  row's schema cannot, and a row's conditions name a field of the same row. No
  list, blocks or write-only field inside a row. `unique: true` on a row's
  select offers each value to one row only, and a save sending one twice is
  refused under the later row.
- Choices that follow another field:
  `cityId: { relation: 'cities', where: { country_id: 'country' } }` offers the
  cities of the country picked, and a save checks the row it was sent. A
  related resource that pages on the server (the default) is asked for its
  rows as the field changes, through its own filters, so it declares each
  column: `filters: ['country_id']` on `cities`. An option of a select can
  carry its own `visible` the same way, also checked on save.
- A custom field's `values` prop is the rest of the form as the visitor types,
  read as the save reads it (`typeof values.name === 'string'`); nothing in it
  is checked, so work a charged figure out again on save.
- `steps: true` shows the create form one section at a time; Next asks the
  save about that step's fields and writes nothing.
- `duplicate: { except: ['sku'] }` offers Duplicate, opening the create form
  filled from the record, minus `except`, files and write-only fields.
  `duplicate: true` copies everything else.
- `quickCreate: true` creates the resource in a sheet from its list page, and
  from a **+** beside every relation select that points at it.
- A `datetime` field is in the renderer's zone and saved as the instant: set
  `TZ=` on the renderer to the zone editors work in (usually
  `APP_TIMEZONE`'s); without it, UTC.
- A page of your own (settings, a report) goes in the panel's folder, inside
  its layout and guard, linked from the sidebar:
  `definePanel({ nav: [{ label: 'Settings', href: 'settings', icon: Settings }] })`.

**Checked as it is typed** (press 0.59): a resource form checks its
schema's JSON Schema in the browser - formats, choices, lengths - as each field
is left and before a submit, with nothing to set; the messages are the `check*`
keys in `messages`. To ask the server about a field as it is left (an email
already taken), name it: `precognitive: ['email']` on the resource or the
blueprint, `true` for every field. On a create form with steps,
`steps: { server: false }` checks each step in the browser alone and leaves
the server's checks to the submit.

**Unsaved changes** (press 0.57): a record form asks before it is left, in the
panel's own dialog. `definePanel({ unsavedChanges: false })` turns it off, and
the words are `messages`: `leaveUnsaved`, `leaveUnsavedDescription`, `leave`,
`stay`. A theme of your own gets `unsavedChanges` in its `Form` props and has
to act on it.

**Uploads**: `fields: { photo: { type: 'image', storage, maxSize } }` on a
`z.url()` property (`type: 'file'` with `accept: '.pdf'` for documents), in a
resource, a block or a public form. `storage` is
`{ put(file, { field, tenant }) => Promise<string> }`; the string is what the
record saves. Press ships none: write to the bucket your Laravel disk reads,
since `rpc()` carries JSON and Laravel gets the url, not the file. Uploads are
stored only after the rest of the form passes.

**Straight to the bucket** (press 0.56): give `storage` `{ presign, claim }`
instead of `put`, each an `rpc()` to Laravel. The browser then uploads to the
bucket and the app never carries the file:

```ts
import type { DirectStorage } from '@rsc-kit/press'

export const uploads: DirectStorage = {
  presign: () => rpc('Uploads.presign'),
  claim: (key, { field, maxSize }) => rpc('Uploads.claim', key, field, maxSize ?? null),
}
```

- `Uploads::presign()` returns
  `['key' => $key, ...Storage::disk('s3')->temporaryUploadUrl($key, now()->addMinutes(10))]`
  with a fresh temporary `$key`.
- `Uploads::claim()` runs on save and returns the url to store. Nothing else
  has seen the bytes: check the type from them and the size there, and refuse
  with a `ValidationException` under `$field`. Copy the file out of the
  temporary prefix, never move it - a refused save claims the same key again.
- Copy only the file you checked: the signed url still works, so another file
  can take the key after the check. And not with `$disk->copy()`, which keeps
  the type the browser sent. With `$s3 = $disk->getClient()`, read the bytes,
  the size and the ETag in one request, then copy on that ETag:

  ```php
  $sent = $s3->getObject(['Bucket' => $bucket, 'Key' => $disk->path($key), 'Range' => 'bytes=0-1023']);
  $type = (new \finfo(FILEINFO_MIME_TYPE))->buffer((string) $sent['Body']);
  $size = (int) Str::afterLast($sent['ContentRange'], '/');
  // refuse on $type or $size, then:
  $s3->copyObject([
      'Bucket' => $bucket,
      'CopySource' => $bucket.'/'.$disk->path($key),
      'CopySourceIfMatch' => $sent['ETag'],
      'Key' => $disk->path($kept),
      'MetadataDirective' => 'REPLACE',
      'ContentType' => $type,
  ]);
  ```

  `$bucket` is `$disk->getConfig()['bucket']`. Catch `S3Exception` and refuse
  the field on a 404, 412 (the file changed) or 416 (it is empty).
- It needs `RSC_SIGNING_SECRET` in production, the bucket's CORS allowing the
  site, the bucket in `connect-src` under a CSP, and a lifecycle rule that
  empties the temporary prefix.
- Without JavaScript the field is refused, unless `storage` has `put` too.

An image field refuses SVG unless `accept` names it (`'image/svg+xml'` or
`'.svg'`): a wildcard like `'image/*'` takes only what the bytes prove - PNG,
JPEG, GIF, WebP, AVIF, PDF. One with nothing provable under it (`'text/*'`,
`'video/*'`) throws when the field is defined; name the types instead
(`'text/csv,.csv'`).

## Environment

- A browser-readable variable starts with `VITE_` and is read as
  `import.meta.env.VITE_…`. There is no `process` in the browser, and the
  build refuses a `PUBLIC_*` variable.
- `RSC_HOST_CALL_SECRET` and `APP_URL` (or `RSC_BACKEND`) are read by both
  Laravel and the renderer from the app's `.env`.
- To rotate `RSC_HOST_CALL_SECRET`, change Laravel first. Give it the new
  value with the old one as `RSC_HOST_CALL_SECRET_PREVIOUS`, so it accepts
  either. Then give the renderer the new value, then remove
  `RSC_HOST_CALL_SECRET_PREVIOUS`. No call is refused (rsc-kit/laravel 0.21;
  before that, change both together).
- `RSC_SIGNING_SECRET` is the renderer's, for `refreshOn` and uploads
  that go straight to the bucket: a long random
  string, the same on every instance. It is not the host-call secret and
  does not fall back to it. In production, an app that uses `refreshOn`
  without it refuses to serve.
- Never set `NODE_ENV` for the renderer. A built renderer
  started with no `NODE_ENV` sets the one it was built with in its own
  process before the app loads, so `process.env.NODE_ENV` and a typed
  `env.NODE_ENV` are `production` there. Laravel's `APP_ENV` is a separate
  setting.
- `RSC_STREAM_KEEPALIVE_MS` (the renderer, default 8000): set it below the
  idle timeout of anything in front that drops quiet connections, or open
  tabs keep reconnecting.
- `RSC_BROADCAST` (Laravel), `RSC_BROADCAST_URL` and `RSC_BROADCAST_KEY` (the
  renderer): announce each change on Laravel's broadcasting so tabs hear it
  at once. `RSC_BROADCAST_CHANNEL` renames the channel.
- `RSC_VERSIONS` (`cache` or `database`), `RSC_VERSIONS_STORE`,
  `RSC_VERSIONS_TABLE`, `RSC_VERSIONS_CONNECTION`: where `Rsc::changed()`
  keeps versions. `RSC_VERSIONS_KEEP_DAYS` (30): how long an unchanged name
  is kept.

## Commands

```sh
php artisan rsc:install          # config, both secrets, and the JavaScript half
php artisan make:rsc-action ...  # an action, or --rpc for an rpc() class
php artisan rsc:host-manifest    # rsc-host.json; Vite runs it for you
php artisan rsc:prune-versions   # delete refreshOn versions nobody changed in 30 days
php artisan optimize             # includes rsc:cache, the discovered callables
npm run dev                      # Vite is the renderer
npm run build                    # .output/
npx rsc-kit-typegen && npx tsc --noEmit   # route types and rpc() names, then the typecheck
```

`rsc:install` runs `rsc-kit init` in the terminal, which asks about the React
Compiler, Tailwind, shadcn/ui and oxlint - never a validation library or typed
env, since FormRequests and `.env` do both. `composer require` cannot ask.
Where `resources/css/app.css` imports Tailwind, the `styles.css` init writes
imports it, and shadcn's `components.json` should name that file.

## Development

Serve the app through Herd, Valet or PHP-FPM and open its own address. `npm
run dev` writes `public/rsc-hot`, and Laravel hands every url it does not
route to the dev server.

One dev server per app. A second `vite` in the same app names the first:
two at once would share Vite's pre-bundle cache and break each other
(`ERR_OUTDATED_OPTIMIZED_DEP`). In a terminal it exits, saying where the first
one is; under a runner (`composer dev`, Herd's `artisan dev`) it waits and
starts when the first stops, so a `vite` that sits waiting there is not hung.
`composer dev` may already be running one; use it.

A server action that fails in development opens Vite's error overlay with
Laravel's exception - its class, message and the first frame in `app/` -
when `APP_DEBUG=true`. Read it there, not as "Server action failed with 500".
Production answers a bare 500.

A link whose request nothing answers - `npm run dev` stopped, a deploy
restarting - loads the url as a document while the browser says it is online,
so the browser's own error page shows. Offline, the page stays, `useOnline()`
is `false` and `window` gets an `rsc-navigate-error` event. Do not add a fetch
wrapper or a reload for it.

Every dev page has a badge in its corner saying how production will answer it
- stored whole, kept, asks the backend, private - and, clicked, what this render
read: "calls rpc("Shared.user")", "reads cookies() in Header". Read it (or
`X-RSC-Kit` on a built server) before adding `connection()`, moving a read
under `<Suspense>` or exporting `revalidate`. `rscKit({ devOverlay: false })`
turns it off.

Laravel's skeleton ships an empty `public/favicon.ico` and a
`public/robots.txt`. A file in `public/` is served before the app, so it hides
`app/favicon.ico` or `app/robots.ts` (Herd answers the empty favicon 404).
The dev server names it; delete the `public/` one.

`php artisan serve` has one worker by default and cannot do this: the
proxying request holds it while the page's `rpc()` calls need another. Use
`PHP_CLI_SERVER_WORKERS=4` in `.env` with `php artisan serve --no-reload`, or
open the renderer's address directly.

## Testing

- PHP: Pest, against the callables and actions as ordinary classes.
- JavaScript: `createTestApp` from `@rsc-kit/core/testing` builds the app and
  fetches pages with no server. Laravel's side is answered in the test:

```ts
import { createTestApp, hostReply, HOST_MIDDLEWARE } from '@rsc-kit/core/testing'

const app = await createTestApp({
  host: {
    'Orders.recent': () => [{ id: 1, number: 'A-1' }],
    [HOST_MIDDLEWARE]: ({ headers }) =>
      headers.get('cookie')?.includes('laravel_session') ? true : hostReply.unauthenticated(),
  },
  backend: (request) => new Response('the login page'),   // urls Laravel serves
})
```

`hostReply` also has `unauthorized()`, `redirect(to)`, `refuse(status,
message)`, `invalid(errors)`, `revalidating(result, ...regions)` and
`settingCookies(result, ...cookies)`.

For `refreshOn`, `testChanges()` answers the renderer's version asks the way
Laravel does, and its `changed()` stands in for `Rsc::changed()`:

```ts
import { testChanges } from '@rsc-kit/core/testing'

const changes = testChanges()
const app = await createTestApp({ host: { ...changes.host, 'Repos.list': () => repos } })

changes.changed('team:1:repos')   // what the webhook would say
```

`app.watched(path)` says what each region of a page refreshes on, for that
url - `page` for the page's own, a section's name for each section's - so a
test checks the names without reading the payload:

```ts
expect(await app.watched('/t/acme')).toEqual({ page: ['team:acme'], repos: ['team:acme:repos'] })
```

`hostReply.settingCookies(result, 'laravel_session=...')` stands in for a
callable that logs someone in.

`app.markup(path)` is the page with every `<script>` taken out. Assert on it,
not on `app.fetch()`'s body: the document carries the page's own payload, so
text that is not on screen is still in the raw HTML.

A client component that calls a stub is tested by mounting it, with happy-dom
and `act`, and replacing the module the stubs come from. Register the DOM from a
module the test file imports **first** (`import './dom'`), not in `beforeAll`:
a library such as Base UI checks for a DOM when it is imported and keeps the
answer. Never register it in a global preload - it replaces `Request` and
drops the `Cookie` header, and `createTestApp` refuses to run while one is
registered. Run `bun test --isolate`, since `mock.module` is process-wide. The
test that matters is the one where the stub resolves `{ redirected }` and no
success is shown.

## Pages a Cache May Keep

`export const revalidate = 60` in a page (or a layout; the smallest wins) lets a
shared cache keep the page for that many seconds. It is sent public only when
the render read nothing of the visitor; anything else sends it
`private, no-store`, with a `Cache-Status` header naming why and a log line
naming what read.

The renderer keeps a public one itself - ISR, with or without a CDN:

- A repeat request is answered from the kept copy, `X-RSC-Kit: cached`,
  without calling Laravel. Past `revalidate` the old copy goes out at once
  and one render replaces it behind the visitor.
- `Rsc::changed('posts')` makes the next request for any page that used a
  `posts`-tagged `cache()` answer render fresh, on every renderer instance,
  never stale. Laravel keeps the versions, so nothing more is installed for
  several pods.
- It is kept in `installCacheStore()`'s store (Redis) or 64 MB of the
  renderer's memory. It is off in dev and with `pageCache: false`.
- From core 0.55 `npm run build` renders it, as Next.js ISR does, and the
  first visitor gets the stored copy. A page that throws while rendering fails
  the build, so the database its `rpc()` calls read must be reachable from the
  build. A page Laravel's middleware guards, an unlisted `[param]`, a
  `redirect()` or `notFound()`, `await connection()`, or Laravel not answering
  at all leaves it to its first visit, with the reason in the build's output.
  `export const prerender = false` beside `revalidate` does the same for one
  page; `RSC_PRERENDER=0` in the build's environment renders nothing at build,
  for a pipeline that has no database.

- Its `rpc()` calls reach Laravel as nobody: no cookie, no `Authorization`,
  and a cookie Laravel sets is dropped. `auth()->user()` is null there.
- `cookies()`, `headers()`, `request()` or `connection()` anywhere in the
  render, Laravel route middleware declared in its `middleware.ts` (it runs
  against the visitor's session), or a cookie on the answer sends it private.
- A page that shows who is signed in is not one to keep. Leave `revalidate`
  off it.
- An `rpc()` wrapped in `cache(fn, { key, revalidate, tags })` puts its tags
  on the kept page as `Cache-Tag`, so a CDN that purges by tag can drop it
  when one changes. With `CDN_PURGE_URL` set (the only name read:
  `RSC_PURGE_URL` and `HOMEPORT_PURGE_URL` no longer are, and a published
  `config/rsc.php` that still names either wants
  `'purge_url' => env('CDN_PURGE_URL')`),
  `Rsc::changed()` posts that purge itself, after the transaction commits
  and the response has gone. Call it after the write, never before. A 429 is
  tried once more as a queued `RetryPurge` job, so that retry needs
  `queue:work` running; on a sync queue the PHP worker waits instead, up to
  five seconds, after the response. Whether the edge answered is `hit` in
  its own entry in `Cache-Status` - named `homeport`, from Homeport's next
  engine release - never `X-RSC-Kit`, which is stored with the copy.
- A public page also sends `CDN-Cache-Control` with the same lifetimes, for a
  CDN that reads it. Homeport's edge caches on nothing else, and strips it
  before the answer leaves, so it is not missing when a browser does not show
  it there.

## Content Security Policy

A strict policy goes in the renderer's config, never in Laravel:

`rsc:install` writes none, because an existing app may load scripts a policy
would refuse. (A new JavaScript app from `create-rsc-kit` gets one by default
from 0.54.) Add it yourself:

```ts title="vite.config.ts"
rscKit({ contentSecurityPolicy: {} })   // default-src 'self', no 'unsafe-inline'
rscKit({ contentSecurityPolicy: { extend: { 'frame-src': 'https://challenges.cloudflare.com' } } })   // 0.43+
rscKit({ contentSecurityPolicy: { directives: { 'img-src': ["'self'", 'data:'] }, reportOnly: true } })
```

`extend` adds sources to the default policy and keeps `'self'`; `directives`
replaces the default whole. Use `extend` to allow one more origin. Both together
fail the build.

The engine adds what each page's own inline code needs: hashes on a page the
build stored, a kept page or a shell, and a nonce, new per response, where a
page streams. `vite dev` sends the same policy plus `'unsafe-eval'` (React's
development build needs it; never in a build) and the local dev server in
`connect-src` (`ws://localhost:*`, Vite's HMR socket on a `my-app.test` page),
so a refusal shows while you work. An inline script or style refused only on
a `.test` page may be Herd Studio's injection, not the app's. Every dev page renders per request: your own inline `<script>` or
`<style>` is refused there even on a page the build would store.

- An inline `<style>` or `<script>` the app writes runs only in a stored page
  or shell. Inside a `<Suspense>` hole, on a per-request page or after a
  navigation it is refused: put CSS in a stylesheet, or add `'unsafe-inline'`
  to `style-src`. `style={{ ... }}` is fine (`style-src-attr` allows it).
- A library that takes a nonce (next-themes, an analytics snippet) is given
  `useNonce()` from `@rsc-kit/core/useNonce`, a client hook. Wrap the provider
  in a `'use client'` component and render that from the root layout. Never
  pass down a nonce read on the server, because a navigation's payload has a
  different nonce from the document's:

  ```tsx
  'use client';
  import { ThemeProvider } from 'next-themes';
  import { useNonce } from '@rsc-kit/core/useNonce';

  export function Theme({ children }: { children: React.ReactNode }) {
    return <ThemeProvider nonce={useNonce()} attribute="class" disableTransitionOnChange>{children}</ThemeProvider>;
  }
  ```

  It returns `undefined` on a page allowed by hash (stored, or a shell's own
  HTML). The library's inline script is hashed there and runs, but a `<style>`
  inserted after hydration (`disableTransitionOnChange`) is refused on a stored
  page with no holes. On such a page, drop the option or add `'unsafe-inline'`
  to `style-src`.
- Do NOT add a CSP package (spatie/laravel-csp) or a middleware setting
  `Content-Security-Policy` on the pages: React never sees its nonce, so
  every streamed page is refused, and two policies are both enforced. With
  Laravel in front (`RendererProxy`), keep such middleware off the proxied
  pages. A `Content-Security-Policy` in `rscKit({ headers })` too is refused
  at build.

## Production

```sh
composer install --no-dev --optimize-autoloader
npm ci && npm run build
```

- Core 0.55 requires React `^19.3.0` (`ViewTransition`): bump `react` and
  `react-dom` with `@rsc-kit/core`.
- Core 0.54 builds with Nitro `3.0.261211-rc` or newer, and a build with an
  older one stops and names the version. Bump `"nitro"` in `package.json` with
  `@rsc-kit/core`, in the same commit.
- On `SIGTERM` the server finishes in-flight requests (`SERVER_SHUTDOWN_TIMEOUT`,
  5 s), calls `shutdown()` from `instrumentation.ts` to close what it opened,
  and exits (core 0.54: as soon as the requests are done). A queue worker or
  `php artisan` process is Laravel's and stops on its own.

- Tracing (core 0.58): register an OpenTelemetry SDK inside `register()` in
  `resources/js/instrumentation.ts` and every request is traced - the route,
  each render until its stream ends, middleware, actions, queries and each
  `rpc()` call - with no context manager. Each `rpc()` call sends a
  `traceparent` header; rsc-kit/laravel reads none, so Laravel's side joins
  the same trace only through a PHP OpenTelemetry SDK that reads it.

- The build runs `rsc:host-manifest`, so PHP must boot on the build machine,
  and the functions pages read, so it needs the database and `APP_URL`
  (`hostManifest.calls: false` turns the second off).
- Run `.output/server/index.mjs` as a service with the app's `.env`. Put the
  renderer in front; it forwards what it does not own to Laravel.
- Block `/__rsc/host-call` from the internet at the web server. The secret
  is required; without one the endpoint is not registered.
- Add the renderer to `trustProxies`, so `url()` and redirects use the public
  origin.
- Behind a load balancer or Cloudflare, set `RSC_TRUST_FORWARDED=1` on the
  renderer, or every visitor's `$request->ip()` is the balancer's and the
  forwarded host and scheme are ignored. Behind two in a row (Cloudflare in
  front of a balancer), `RSC_TRUST_FORWARDED=2`. The hops are counted from the
  right, never the leftmost, which the visitor wrote.
- Real-visitor web vitals: `<WebVitals endpoint="/api/vitals" />` from
  `@rsc-kit/core/web-vitals` in the root layout, with `web-vitals` installed.
  The endpoint is a route in `routes/api.php` - `routes/web.php` answers the
  beacon 419. Store each metric by `id`, keep its last value, and read the
  75th percentile per path.
- With `refreshOn`: set `RSC_SIGNING_SECRET` on every renderer instance, and
  keep versions where every server reads them - a shared cache store, or
  `RSC_VERSIONS=database`.
- A release step is `php artisan migrate` and a queue worker is `php artisan
  queue:work`: Laravel's, run where Laravel runs. A file in `src/commands` is
  for work the renderer itself needs, run as `node .output/server/commands.mjs
  <name>` (`./app <name>` in a compiled binary). It returns its exit code, and
  it does not import `instrumentation.ts` unless it exports `register = true`:
  only then are that file's environment checks and `register()` run for it.
  Never `node .output/server/index.mjs <name>`: that is the server, and it
  starts.
- Moving domain (`www` to the bare domain, an old domain to a new one) with
  `offline: true`: redirect everything on the old origin but keep serving `/sw.js`
  there, unredirected, for a few weeks. A browser never updates a worker whose
  script redirects, so a returning visitor's worker would serve the old
  origin's stored pages and the offline page instead of the redirect. From
  0.42.1 the worker also unregisters itself when a request fails because its
  url now redirects.

## Do Not

- Import `rpc`, or call it from a client component.
- Write `route.php`, a socket, `rsc:serve`, or anything that renders in PHP.
- Edit `server-actions/` or `rsc-host.json` by hand, or import from
  `server-actions.generated` (gone in 0.41).
- Write a `src/commands` file to migrate the database or drain Laravel's
  queue; those are `php artisan`.
- Add `loading.tsx` to fix a refused route; move the read into a slot.
- Check access in a layout; use `middleware.ts`.
- Poll with `usePolling` for data the backend can announce: `refreshOn` plus
  `Rsc::changed()`.
- Put `shared: true` on a section that shows anything per visitor.
- Reuse `RSC_HOST_CALL_SECRET` as `RSC_SIGNING_SECRET`; they are two keys
  for two jobs.
- Use the old `laravel-rsc/form` or `rscRoutes` imports; it is
  `@rsc-kit/core/form` and `rscKit` from `@rsc-kit/core/vite`.
