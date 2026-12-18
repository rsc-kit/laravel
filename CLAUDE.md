# rsc-kit for Laravel

## Overview

React Server Components with Laravel behind them. The renderer — a JS process
running `@rsc-kit/core/host` — owns the request: routing, rendering,
prerendering and static serving. Laravel answers what only it can: the data,
the session, and whether a route may render.

The package is `rsc-kit/laravel` (namespace `RscKit\`). It is about 400 lines,
and there used to be 7,300: everything the renderer now owns lived here, in two
implementations that could and did disagree.

## Architecture

- `src/` — the service provider, the host-call endpoint, the callable registry, the middleware runner
- `tests/` — Pest (Unit + Feature)

The JavaScript half is a separate package, `@rsc-kit/core`, in its own
repository (`~/Herd/rsc-kit`). Nothing here loads it: the two processes speak
HTTP, so PHP no longer locates, launches or supervises a runtime.

## Key Conventions

- PHP follows Laravel conventions with Pint formatting
- Client components use `"use client"`, server actions `"use server"`
- Route middleware is declared in a colocated `middleware.ts`, in Laravel's own vocabulary
- Always run `vendor/bin/pint --dirty --format agent` after modifying PHP files

## Testing

`vendor/bin/pest --compact` from the package root.

What it covers is what is left: reflection-based discovery, the host-call
endpoint's contract, and the middleware runner. Rendering is the engine's, and
its tests live in `~/Herd/rsc-kit` — a rendering regression cannot be caught
from here, because nothing here renders.

## The Boost Skill Is Part of the Engine's Change

`resources/boost/skills/laravel-rsc-development/SKILL.md` is what an agent reads
in an app built on this package, and it describes the engine's behaviour from
another repository. When a change in `rsc-kit` alters what an app author can
observe or must do, the skill says so here - in a PR **merged after the release
that carries it**, since an agent follows a skill to an import that does not
exist yet - and `tests/Unit/BoostSkillTest.php` gets a line for it. The engine's
side of the same list is `packages/mcp/tests/coverage.test.ts`, and the rule is
in `~/Herd/rsc-kit/CLAUDE.md`.

## Development Setup

- Package source: `/Users/ramonmalcolm/Herd/lara-bun`
- Integration app: `/Users/ramonmalcolm/Herd/larabun-docs` — local test bed only, never pushed. Both read `RSC_HOST_CALL_SECRET`.
  Serve it through Herd. `php artisan serve` is `php -S`, one worker by default, and cannot host this as-is: the
  proxying worker holds the only one, the page's host calls reach a server with nobody to answer them, and they time
  out after 30s into a 200 whose data is missing. `RendererProxy` refuses that shape up front rather than letting it
  hang, and stands down when the server has workers: `PHP_CLI_SERVER_WORKERS=4` in `.env` **and** `serve --no-reload`
  (Laravel's rule — without the flag it warns and starts one worker anyway). The way around without either is to open
  the renderer directly and let Laravel answer host calls only.
- After package changes: `composer update rsc-kit/laravel` in consuming apps
- After TS changes: rebuild with Vite, then restart the renderer

## Critical Patterns

These are not API surface. They are the things that fail silently.

### Discovery Is the Host's, Placement Is the Build's

Server actions are found by PHP and written by the plugin, and the split is
deliberate. Discovery is reflection over the app's own classes — `class_exists`
through Composer's autoloader, `getMethods(IS_PUBLIC)` returning what a class
inherits from parents and traits — none of which a JS reimplementation could do
except by regex, which would silently miss every inherited action. So PHP
discovers and writes `rsc-host.json` (`rsc:host-manifest`, which the app's
`rscKit({ hostManifest })` runs as dev and every build start): `actions`, the
map the engine renders `"use server"` stubs and their declarations from, and
`functions`, every callable name, which the engine turns into the type of
`rpc()`'s first argument so a misspelt name fails the typecheck. Rendering is
the build's because only it knows where the app imports the stubs from and
which global it installs. `make:rsc-action` writes the manifest too, for an
rpc class as well as an action, loading the class by path first so a
classmap-authoritative autoloader does not skip what was written a moment
ago; the engine's dev server watches the file and restarts, so the stub is
importable when the command returns. Discovery recurses under `app/Rsc`:
`make:rsc-action Billing/Invoices` nests the class, and a top-level glob
never found it.

`actions` is an object even when empty — `json_encode` writes an empty PHP
array as `[]`, and the engine reads a map. The global's name (`rpc`) is the engine's:
`rscKit({ hostGlobal })` renames it, and nothing here needs to know.

### The React Tree Wins The Urls It Has

`RendererProxy` is a fallback, so a url Laravel routes never reaches it - and a
fresh application routes `/` to its welcome page. The package therefore also
registers every page and `route.ts` from the table the build writes
(`bootstrap/rsc/vite/routes.json`, `config('rsc.routes_manifest')`) as explicit
routes to the proxy, in an `app->booted` callback. After `booted`, not at boot:
Laravel keeps one route per method and uri and the last registered wins, and
`routes/web.php` loads in the app's own booted callback, registered earlier.
Registered at boot, the page lost `/` to the welcome route; this is the order
that makes the documented rule true.

With `route:cache` the pages are already in the cached table - the command
boots a fresh application, this callback runs in it - so they are not
registered again on each request, unless `routes.json` is newer than the
cache. Every host call of a render paid that rebuild, a few microseconds a page.

Pages are GET and HEAD routes, but from core 0.58 an action is POSTed to its
page's url - and Laravel keeps one route per method and url, so Fortify's
`POST /login` took the login page's action. `ActionsReachTheirPage`, a global
middleware that runs before routing, hands a POST the engine marked as an
action (`X-RSC-Action`, or `$ACTION_ID_`/`$ACTION_REF_` without JavaScript) to
the page route a GET of that url would match. Every other POST is routed as
before.

### A Refusal Must Never Look Like Silence

Two places decide whether a page renders, and both fail closed on purpose.

`RouteMiddleware::run()` returns true only when Laravel's pipeline reached the
end. Everything else throws, and the engine treats anything that is not a
literal `true` as a refusal — so a middleware that aborts, redirects or simply
errors keeps the page from rendering rather than being read as silence.

`HostCallDispatcher` keeps the outcomes apart rather than collapsing them. A
refusal is 422 with its fields in `validationErrors`; unauthenticated is 401,
unauthorized 403; a middleware that aborted keeps its own status. A redirect is
answered **200** with the destination in the body, never as a 3xx — an HTTP
client follows one transparently, so a real redirect would send the host call
itself to the destination and hand back whatever it found as the result.

`hash_equals('', '')` is TRUE, which is why an unconfigured secret is checked
before the comparison rather than trusted to it.

A body with `calls` is a batch — several calls the renderer issued in one tick
of a render — streamed as NDJSON, one line per call the moment it finishes,
each with its `index`, the status it would have had alone and its own
`revalidate`, so the renderer resolves a fast read while a slow one is still
running. Every call is answered: a refusal in the third is that call's answer,
not a reason to leave the fourth out. Headers leave before the first call runs,
so a cookie queued by a batched read has nothing to ride on; reads do not set
cookies, and an action is never batched.

### Every Action Says Who May Call It

A server action is a public endpoint whatever page shows its button, so each
one under the actions directory is guarded - a `#[Middleware]` or `#[Authorize]`
that still applies after `#[WithoutMiddleware]` - or says `#[PublicAction]`.
`CallableRegistry::audit()` fails `rsc:host-manifest` and `rsc:cache` on one
that says neither, says both, or takes a parameter nothing checks (no type,
`mixed`, `array`, `object`: an array comes through a FormRequest). The
manifest's `standings` is what the engine reads, and from 0.52 it refuses a
manifest without them.

At runtime an undeclared action is answered as a name nobody registered - the
case is a manifest gone stale since the class lost its guard. A parent's
`#[PublicAction]` does not reach a child: public is said where the action is
written, and an inherited helper on a guarded class is exactly the accident
this exists for.

`probe: true` runs the guards and nothing else - not the FormRequest, not the
method - and answers `{"probe": "passed"}` or the refusal. An rpc() function
has no standing: the renderer calls it with the secret, never a browser.

### CSRF Is Deliberately Not on the Endpoint

The endpoint carries the session middleware — the renderer forwards the
visitor's cookie, `EncryptCookies` decrypts it, `StartSession` binds their
session, and a function reading `auth()->user()` finds the person the page is
being rendered for.

It does not carry `VerifyCsrfToken`, and with it every call answers 419. CSRF
protects a browser from being tricked into posting with the user's cookies; the
caller here holds a shared secret, which a browser cannot be tricked into
sending. The alternative was asking every application to add an exception in
`bootstrap/app.php`.

`AddQueuedCookiesToResponse` is what lets a call log someone in: a cookie queued
during it reaches this response, and the renderer puts it on the page's.

### A Failed Render Is Not a Page to Freeze

React reports a failed row *inside* the payload rather than by rejecting — a
rejection inside a Suspense boundary never reaches the caller — so a render
"succeeds" and the result looks storable. It is not: the browser decodes that
row, throws, unmounts the document, and shows a blank page with the error
nowhere near its cause. Worse, the file outlives the build.

This cost three pages in the docs app, blank on every visit until someone
rebuilt, with nothing in the console.

### What Moved to the Engine

Routing, rendering, prerendering, static serving, the header protocol, redirect
delivery and partial-navigation depth all live in `@rsc-kit/core` now. There
used to be a second implementation of each here, and they drifted twice — an
interception that answered with a whole segment instead of the slot, and a PPR
shell probe that dropped its page key. Both looked like working code.

Engine behaviour is documented in `~/Herd/rsc-kit/CLAUDE.md`. Do not
reintroduce a copy of it here.
