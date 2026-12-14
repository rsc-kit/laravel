# The host-call protocol

What the renderer sends Laravel and what Laravel answers, as this package
implements it. The contract every backend answers is
[docs.rsc-kit.dev/hosts/your-own-backend](https://docs.rsc-kit.dev/hosts/your-own-backend);
this is the same contract, with where each part lives in `src/`.

The renderer (`@rsc-kit/core`, under Vite in development and Nitro in
production) owns routing, rendering, prerendering and static serving. Laravel
answers one endpoint, over plain HTTP. There is no socket, no framing and no
PHP-side rendering.

## The endpoint

`POST /__rsc/host-call` (`rsc.host_call_path`, `RSC_HOST_CALL_PATH`),
registered only when `RSC_HOST_CALL_SECRET` is set — absent, not open.

```http
POST /__rsc/host-call
Content-Type: application/json
X-Rsc-Host-Secret: <RSC_HOST_CALL_SECRET>
Cookie: <the visitor's, forwarded unchanged>
Authorization: <likewise, if the page request had one>

{ "function": "Orders.recent", "args": [5] }
```

- **The secret is checked first**, in constant time, before anything is
  dispatched; a missing or wrong one is **403**. An empty configured secret
  authorises nobody: `hash_equals('', '')` is true, so it is rejected before
  the comparison rather than trusted to it (`HostCallDispatcher::authorises`).
- **`Cookie` and `Authorization`** are the only headers the renderer
  forwards. The route carries `EncryptCookies`, `AddQueuedCookiesToResponse`
  and `StartSession`, so `auth()->user()` inside a call is the visitor the
  page is being rendered for. A build doesn't post here at all: see
  [During a build](#during-a-build).
- **No CSRF.** `VerifyCsrfToken` is deliberately not on the route: CSRF
  protects a browser tricked into posting with its cookies, and the caller
  here holds a secret a browser cannot be tricked into sending.
- **`function`** is the name `rpc()` was given: `Class.method` for a class
  under `app/Rsc`, the class name for an invokable one. **`args`** is
  positional, exactly as passed, and must be a list.

Malformed requests: a body that is not a JSON object, a missing `function` or
non-list `args` is **400**; a name nothing is registered for is **404**,
listing the registered names only under `app.debug`.

## The reply

JSON. The fields keep the outcomes apart, so the renderer never reads a
message to tell an invalid form from a broken server
(`HostCallDispatcher::dispatch`):

| outcome | thrown in PHP | status | fields |
| --- | --- | --- | --- |
| the answer | — | 200 | `result` |
| …and the call marked regions stale | `Rsc::revalidate('orders')` | 200 | `result`, `revalidate: ["orders"]` |
| the input is invalid | `ValidationException` | 422 | `validationErrors: { "email": ["…"] }`, `error` |
| no session | `AuthenticationException` | 401 | `unauthenticated: true`, `error` |
| a session, and still no | `AuthorizationException` | 403 | `unauthorized: true`, `error` |
| go somewhere else | a returned `redirect()`, or `HttpResponseException` | **200** | `redirect: "/login"`, `redirectStatus` |
| a middleware aborted | `HttpException` (`abort(429, 'Slow down')`) | that status | `error`, `refusalStatus: 429` ; a 429 with a `Retry-After` in seconds adds `refusalRetryAfter` |
| refused on purpose | `Rsc::refuse('Still in use', $data)` | 409 unless given | `error`, `refusalStatus`, `refusalData` |
| the function failed | anything else | 500 | `error`, and under `app.debug` `debug` |

- **A redirect is a 200.** An HTTP client follows a 3xx transparently, so a
  real one would send the host call itself to the destination and hand back
  whatever it found as the function's result. `redirectStatus` is the
  redirect's own status (302 unless the middleware said otherwise); the
  engine's default when it is absent is 307.
- **Refusing is not failing.** `validationErrors` is read before `error`, so
  a reply carrying both is a refusal with fields. `error` alone, with a 500,
  is reserved for what the visitor did not cause. A 5xx from `abort()` is
  reported to the log like any other failure.
- **`refusalStatus` makes `error` a message for the visitor.** The renderer
  shows it as written, in an action and in a read, data or no data, and never
  replaces it with a generic one; a reply without it is a failure and is
  replaced. So an `abort()` carries a message worth showing - with none, the
  reply says `Refused.`
- **`refusalRetryAfter` is a 429's wait, in seconds**: the throttle's
  `Retry-After`, `abort(429, '…', ['Retry-After' => 30])`, or
  `Rsc::refuse('…', status: 429, retryAfter: 30)`. The renderer answers the
  action's own 429 with it as `Retry-After`, so a CDN in front can read the
  limit. A date there, or another status, sends none.
- **A failure is reported**, because the endpoint answers it itself and
  Laravel's handler never sees it. Without `app.debug` its `error` is
  `"Server Error"`: the real message may name a query or a path. With it,
  `error` is the message and `debug` says where it happened:

  ```json
  { "error": "boom", "debug": { "type": "RuntimeException", "message": "boom",
    "trace": ["app/Rsc/Orders.php:42", "app/…:17 App\\Rsc\\Orders->recent()", "…"] } }
  ```

  Frames are newest first, paths relative to the app. The renderer puts it on
  the render's error as its `cause`. A refusal never carries one.
- **A result is encoded as `JsonResponse` would**: a `Jsonable`,
  `JsonSerializable` or `Arrayable` at the top level goes through its own
  method. A result JSON cannot carry (`INF`, invalid UTF-8) is that call's
  500, not an exception after the call has run.
- **`revalidate`** is taken on every way out of a call, so a call that marked
  a region and then threw does not leave its mark for the next one.
- A cookie queued during a single call (`Auth::login()`, say) rides on this
  response, and the renderer puts it on the page's.

## Batches

Calls the renderer issued in one tick of a render arrive as one POST:

```json
{ "calls": [ { "function": "Orders.recent", "args": [5] }, { "function": "Me.profile", "args": [] } ] }
```

Answered as **NDJSON** (`Content-Type: application/x-ndjson`,
`X-Accel-Buffering: no`), one line per call, flushed the moment it finishes,
each with its `index` in the batch, the `status` it would have had alone, and
its reply fields:

```text
{"index":0,"status":200,"result":[…]}
{"index":1,"status":401,"unauthenticated":true,"error":"Unauthenticated."}
```

- Laravel runs the calls **in order**, one after another; a fast first read
  still paints before a slow third has begun.
- **Every call is answered.** A refusal in the second is that call's line,
  not a reason to leave the third out. Each call keeps its own `revalidate`.
- At most **50** calls (`HostCallDispatcher::BATCH_LIMIT`, the engine's own
  limit); more is **413**. An empty or non-list `calls` is **400**. Both are
  a single JSON reply, before any line is written.
- Headers leave before the first call runs, so a cookie a batched call queues
  has nothing to ride on. Reads do not set cookies, and an action is never
  batched. The session is saved once, after the last call.

The engine also reads a whole-batch answer, `{ "replies": [ { "status": 200,
"result": … }, … ] }`, one per call in order. This package does not send it
over HTTP.

## Route middleware

A `middleware.ts` beside or above a page names middleware in Laravel's
vocabulary:

```ts
export const middleware = ['auth', 'verified', 'can:update,post']
```

Before anything at or below it renders — including a page frozen at build
time, before the file is served — the renderer calls the reserved function
with the list:

```json
{ "function": "__rsc.middleware", "args": [["auth", "verified", "can:update,post"]] }
```

`RouteMiddleware::run()` resolves the names through the router (aliases and
groups), runs them through Laravel's pipeline against the forwarded request,
and answers `{ "result": true }` only when the pipeline reached its end.
Anything else is a refusal, and the engine reads anything but a literal
`true` as one:

- a middleware that throws answers as the table above — an
  `AuthenticationException` becomes a `redirect` to the login route when the
  app has one, `unauthenticated` when not;
- a middleware that returns a redirect (`verified`, `guest`) becomes
  `redirect` with its status;
- one that returns any other response fails with that response's status, or
  403 when the status would read as success.

`__rsc.middleware` is registered by the service provider, not discovered, and
is left out of the manifest.

## Saying data changed

A page or a section names what it refreshes on:

```ts
export default section('repos', Repos, { refreshOn: ({ params }) => [`team:${params.team}:repos`] })
```

and this side says when that changed — from a webhook, a job, a listener,
anywhere, not only an action:

```php
Rsc::changed("team:$teamId:repos");
```

Every open tab showing it refreshes. A name has a version, a number in the
app's cache that moves when it is said to have changed; nothing else travels.
The renderer reads versions at render and, for every open tab, asks the
reserved function for the ones that moved since:

```json
{ "function": "__rsc.changed", "args": [{ "since": { "team:1:repos": 3 }, "wait": 5000 }] }
```

The answer is `{ "result": { "versions": { "team:1:repos": 4 } } }` — only
the names whose version differs from `since`, an empty object when none does;
a name never changed is at 0. `wait` is how long the renderer would let the
call be held for one to move. Laravel answers at once — a PHP-FPM worker held
open is one the next request waits for — and the renderer asks again on its
interval, a couple of seconds apart. The protocol allows either, which is
what lets the same page run on a backend that can wait and one that cannot.

**What watching costs.** Answering at once means the renderer asks again about
every two seconds while any tab is watching: one small request - a cache read
- per renderer process, for all of its tabs together. That is the default and
the recommendation; Laravel stays the only thing that talks to its database.

**Versions in a table: `RSC_VERSIONS=database`.** For pruning on a schedule, or
for writers outside Laravel:

```sh
php artisan vendor:publish --tag=rsc-migrations && php artisan migrate
RSC_VERSIONS=database
```

`Rsc::changed()` then writes one upsert per name - and on Postgres sends a
`NOTIFY rsc_versions` - and Laravel answers the renderer from the table. It is
the same table Go and the JavaScript stores use, so a cron job or another
service can write to it too.

**Instant, with broadcasting.** If the app has Laravel's broadcasting set up
(`php artisan install:broadcasting`) with a server that speaks the Pusher
protocol - Reverb, Pusher, Soketi - `Rsc::changed()` can announce each change:

```sh
RSC_BROADCAST=true                      # Laravel: announce on every Rsc::changed()
RSC_BROADCAST_URL=wss://ws.example.com  # the renderer: where to listen
RSC_BROADCAST_KEY=your-app-key          # the renderer: the server's app key
```

The renderer subscribes to the `rsc-versions` channel and, on each
announcement, asks `__rsc.changed` at once - so a change reaches the tabs in
a moment, and between changes the renderer asks only every thirty seconds, as
a safety net. The announcement (`rsc.changed`) carries nothing: the channel is
public, so names - which may be one visitor's - never go over it, and
Laravel still answers which moved. It is sent after the surrounding
transaction commits.

**Versions and cleanup.** A version is the time a name last changed, in
milliseconds - one past the old value if that is larger - so it never
repeats, and an old name can be deleted at any time: a tab still holding it
refreshes once. Cache keys expire on their own after `rsc.versions_keep_days`
(30). In database mode, schedule the pruning:

```php
Schedule::command('rsc:prune-versions')->daily();   // --days=N to choose the age
```

`__rsc.changed` is registered by the service provider, not discovered, and is
left out of the manifest. The versions live in the default cache store, or
the one `rsc.versions_store` names: a store every server shares, since a webhook
lands on one server and a tab's stream is held by whichever renderer it
reached.

## rsc-host.json

`php artisan rsc:host-manifest` writes it at the project root, beside
`vite.config.ts`; `--print` writes it to stdout instead. The build reads it
(`rscKit({ hostManifest: { command: ['php', 'artisan', 'rsc:host-manifest'] } })`
runs it as dev and every build start), and `make:rsc-action` writes it too.

```json
{
  "actions": { "orders": { "cancel": "Orders.cancel" } },
  "functions": ["Orders.cancel", "Posts.latest"],
  "types": {
    "Orders.cancel": { "params": [{ "type": "integer" }] },
    "Posts.latest": { "params": [{ "type": "integer" }], "optional": 1, "result": [] }
  },
  "defs": {}
}
```

- **`actions`** maps each module the build writes under `server-actions/` to
  its exports, and each export to the name a call arrives under. Discovered by
  reflection over `app/Rsc/Actions` (`rsc.actions_dir`, by default `Actions` under
  `rsc.dir`), inherited methods
  included: `App\Rsc\Actions\Orders::cancel` is the `cancel` export of
  `server-actions/orders`, called as `Orders.cancel` (the class's short name).
  A class in a folder is a module in one, in kebab case
  (`Billing\SendInvoice` is `billing/send-invoice`), and an `__invoke` is the
  module's `default` export, called by the class's name alone. Always an
  object, even when empty.
- **`functions`** is every name `rpc()` may call, sorted; the build turns it
  into the type of `rpc()`'s first argument.
- **`types`** gives each function's positional `params`, how many trailing
  ones are `optional`, a variadic `rest`, and its `result`, each a JSON Schema
  read from the PHP signature (`Support\HostTypes`). What PHP cannot promise
  the shape of — `array`, a model, a collection, `JsonSerializable` — is an
  empty schema, which is `unknown` (PHP writes it as `[]`). A `Carbon` is a
  `date-time` string; PHP's own classes, `DateTime` included, are left open.
- **`defs`** holds the data classes those schemas refer to by
  `"$ref": "#/defs/Name"`, one TypeScript interface each.
- **`sources`** says where each function is written: `file`, relative to the
  project root, a 1-based `line`, and `name`, what PHP calls it. The build maps
  `rpc()`'s declaration to it, so an editor goes from a call to the method.
  Read by reflection (`Support\HostSources`), so an inherited method or a
  trait's is the file it is in; one outside the application is left out. A
  change here alone restarts nothing and makes nothing stale.

- **`calls`** is the argument that makes this command answer a build's calls
  instead: `["--calls"]`.

## During a build

`php artisan rsc:host-manifest --calls` answers `rpc()` while the build renders
pages (`Build\BuildCalls`): one call a line on stdin, one answer a line on
stdout, until stdin ends.

```text
> {"id":1,"function":"Posts.all","args":[]}
< {"id":1,"status":200,"result":[]}
> {"id":2,"function":"Posts.mine","args":[]}
< {"id":2,"visitor":["who is signed in"],"last":true}
```

- An answer is the endpoint's reply, with its `id` and `status`. It is stored
  with the page, for everyone.
- **`visitor`** is what the function read of whoever is asking; the page streams
  it per request instead. `Build\Visitor` records, and nothing throws, so a
  `catch` in the app can't hide it. Watched: the request's headers, cookies,
  address and user agent, the session, the guards, and a cookie set. The host,
  scheme, path and the call's own arguments are not the visitor's.
- A function under `#[Middleware]` or `#[Authorize]`, or whose
  first parameter is a form request, is answered `visitor` without running.
- **`"last": true`** follows a call that read the visitor: what it left behind -
  a resolved guard, a started session - is not for the next call, so the build
  starts another process for what is left.
- Every answer starts with a newline, so output the app printed cannot join it.

A singleton built at boot that kept the console's request, and a raw `$_COOKIE`,
are not seen.

## Conformance

CI runs rsc-kit's conformance suite against this endpoint on every change
(`.github/workflows/ci.yml`). `tests/Conformance/ConformanceServiceProvider.php`
registers the `Conformance.*` functions and the `conformance-allow` and
`conformance-deny` guards the suite calls, the way an app would; to run it
locally:

```sh
vendor/bin/testbench rsc:host-manifest --print > /tmp/rsc-host.json
PHP_CLI_SERVER_WORKERS=4 vendor/bin/testbench serve --port=8125 --no-reload &
npx -y -p @rsc-kit/core rsc-kit-conformance \
  --endpoint http://127.0.0.1:8125/__rsc/host-call --secret test --manifest /tmp/rsc-host.json \
  --calls "vendor/bin/testbench rsc:host-manifest --calls"
```

The Pest suite covers the same contract from this side: POST the request
shape, assert the reply shape. Rendering is the engine's, and its tests live
with it.
