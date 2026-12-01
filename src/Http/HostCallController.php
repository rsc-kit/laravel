<?php

namespace RscKit\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The Laravel binding for a host call.
 *
 * Deliberately thin: everything that decides anything lives in
 * HostCallDispatcher, which knows nothing about Laravel. This is the shape a
 * second framework would copy — read the secret, decode the body, hand both
 * over — and it is why the same endpoint can exist for Symfony or Slim without
 * the logic being written twice.
 */
class HostCallController
{
    /** Where the flash a render was handed is kept for its later calls. */
    private const KEPT_FLASH = '_rsc_render_flash';

    public function __construct(private HostCallDispatcher $dispatcher) {}

    public function __invoke(Request $request): JsonResponse|StreamedResponse
    {
        if (! $this->dispatcher->authorises($request->header(HostCallDispatcher::SECRET_HEADER))) {
            return new JsonResponse(['error' => 'Bad or missing host secret.'], 403);
        }

        $before = self::sessionBeforePrefetch($request);
        self::believeClientIp($request);
        self::believeClientUserAgent($request);
        self::notePage($request);
        self::noteDraft($request);
        self::keepFlashForRender($request);

        // Decoded here rather than through $request->json(), which throws on
        // malformed input and would surface as a 500 — a caller sending
        // rubbish should be told it sent rubbish.
        $body = json_decode($request->getContent(), true);

        if (! is_array($body)) {
            self::restoreAfterPrefetch($request, $before);

            return new JsonResponse(['error' => 'A host call body must be a JSON object.'], 400);
        }

        // A batch is answered as it goes: one line per call, flushed the
        // moment that call has finished, so the renderer resolves a fast
        // read while a slow sibling is still running and the page's
        // boundaries keep streaming independently. Headers leave before the
        // first call runs, which is the one cost: a cookie a batched read
        // queues has nothing to ride on. A read has no business setting one;
        // an action - a single call, never batched - still gets its cookies.
        if (isset($body['calls'])) {
            if ($refusal = $this->dispatcher->batchRefusal($body)) {
                self::restoreAfterPrefetch($request, $before);

                return new JsonResponse($refusal['reply'], $refusal['status']);
            }

            $calls = $body['calls'];

            return new StreamedResponse(function () use ($calls, $request, $before) {
                self::drainOutputBuffers();

                // That save aged the flash too, and took with it what the
                // render's id handed this request: the page's reads arrive as
                // a batch, and "Profile updated." was gone before the one that
                // shows it ran. Handed again, now that nothing saves first.
                self::keepFlashForRender($request);

                try {
                    foreach ($this->dispatcher->batch($calls) as $line) {
                        echo $line, "\n";

                        if (ob_get_level() > 0) {
                            ob_flush();
                        }

                        flush();
                    }
                } finally {
                    // StartSession saved the session when this response left
                    // the middleware - before this body ran, so before any of
                    // these calls did. What they wrote to it was never stored.
                    // Saved once, at the end, not after every call: each save
                    // ages the flash data, and a second one in one request
                    // discards what the first kept for the next.
                    if ($request->hasSession()) {
                        self::restoreAfterPrefetch($request, $before);
                        $request->session()->save();
                    }
                }
            }, 200, [
                'Content-Type' => 'application/x-ndjson',
                // A proxy that buffers would hold the fast answer behind the
                // slow one, which is the one thing this shape exists to avoid.
                'X-Accel-Buffering' => 'no',
            ]);
        }

        ['status' => $status, 'json' => $json] = $this->dispatcher->respond($body);

        // StartSession saves once this returns.
        self::restoreAfterPrefetch($request, $before);

        return new JsonResponse($json, $status, [], 0, true);
    }

    /**
     * What the visitor's session held when a prefetch's call began.
     *
     * A prefetch is a page the visitor has not opened: its link came into
     * view, or was hovered. Its guards still run and its reads still answer,
     * but nothing it does is kept. The `auth` middleware on a settings link,
     * prefetched just after logout, stored it as url.intended, and the next
     * sign-in landed there instead of on the dashboard. A flash would be
     * spent the same way, by a page nobody saw.
     *
     * Null when the call is not a prefetch's. A cookie queued during one is
     * dropped by the renderer.
     *
     * @return array<string, mixed>|null
     */
    private static function sessionBeforePrefetch(Request $request): ?array
    {
        // An action's call names the page it was posted from, and an action
        // is something the visitor did: what it writes is kept, whatever
        // else the call says. The renderer never sends both; this holds if
        // one ever does.
        if ($request->header(HostCallDispatcher::PREFETCH_HEADER) !== '1' || $request->hasHeader(HostCallDispatcher::PAGE_HEADER)) {
            return null;
        }

        // Laravel's own word for it: $request->prefetch() reads Sec-Purpose,
        // so app code and packages that already skip work on a browser's
        // prefetch skip it on this one too. Believed only past the secret.
        $request->headers->set('Sec-Purpose', 'prefetch');

        return $request->hasSession() ? $request->session()->all() : null;
    }

    /**
     * Put the session back as the prefetch found it, before it is saved.
     *
     * The save still runs, and it ages the flash: what was handed to this
     * request would be gone at the next. So what the session held is put
     * back as not yet handed to anyone - new rather than old - and the save
     * ages it into exactly the state it was in.
     *
     * @param  array<string, mixed>|null  $before
     */
    private static function restoreAfterPrefetch(Request $request, ?array $before): void
    {
        if ($before === null) {
            return;
        }

        $before['_flash'] = [
            'old' => [],
            'new' => array_values(array_unique([...(array) ($before['_flash']['old'] ?? []), ...(array) ($before['_flash']['new'] ?? [])])),
        ];

        $request->session()->flush();
        $request->session()->replace($before);
    }

    /**
     * Make `$request->ip()` the visitor's.
     *
     * The call comes from the renderer, so the address it arrives from is the
     * renderer's and the same for every visitor: a throttle keyed on it was
     * one bucket for everyone, and a sign-in limited to five attempts a
     * minute was five for the whole site. The renderer sends the address its
     * own server saw, and it is believed here only because the secret has
     * just said who is sending it.
     *
     * The forwarded chain goes with it. Under trustProxies('*') the renderer
     * is a trusted proxy and a chain would win over the address set here.
     */
    public static function believeClientIp(Request $request): void
    {
        $ip = trim((string) $request->header(HostCallDispatcher::CLIENT_IP_HEADER, ''));

        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return;
        }

        $request->server->set('REMOTE_ADDR', $ip);

        foreach (['X-Forwarded-For', 'Forwarded', 'X-Real-Ip'] as $name) {
            $request->headers->remove($name);
            $request->server->remove('HTTP_'.strtoupper(str_replace('-', '_', $name)));
        }
    }

    /**
     * Make `$request->userAgent()` the visitor's.
     *
     * The call's own User-Agent is the renderer's runtime, the same for every
     * visitor, so a log, a list of signed-in devices or an audit entry
     * recorded one browser for everyone. The renderer sends the visitor's
     * beside their address, believed on the same terms: past the secret.
     */
    public static function believeClientUserAgent(Request $request): void
    {
        $agent = trim((string) $request->header(HostCallDispatcher::CLIENT_USER_AGENT_HEADER, ''));

        if ($agent === '') {
            return;
        }

        $request->headers->set('User-Agent', $agent);
        $request->server->set('HTTP_USER_AGENT', $agent);
    }

    /**
     * Keep the page an action was posted from, for its guards.
     *
     * The call is a POST to this endpoint, so a guard on the action read this
     * url: `signed` refused every link, and nothing had the page's params.
     * The renderer sends the page beside the call - believed past the secret,
     * as the address is - and CallableRegistry runs the guards against a
     * request for it. Only a url and string params; anything else is no page.
     *
     * It is the call's Referer too, as the browser's would have been on the
     * form's own post: what back() and url()->previous() read, so an action
     * that answers back() returns the visitor to the page they were on.
     */
    /**
     * Hand every call of one render what was flashed for it.
     *
     * A flash lasts one request, and a render is several: the route's guards,
     * then each read. The first spent it, and the read that showed it found
     * nothing - Fortify's "We have emailed your password reset link" never
     * reached the page. So the first call of a render keeps what it was
     * handed, under the render's id, and every later call carrying that id is
     * handed it again for its own request alone. The next render's id finds
     * the keep is not its own and starts over, from what was flashed since.
     */
    private static function keepFlashForRender(Request $request): void
    {
        $render = $request->header(HostCallDispatcher::RENDER_HEADER);

        if (! is_string($render) || $render === '' || ! $request->hasSession()) {
            return;
        }

        $session = $request->session();
        $kept = $session->get(self::KEPT_FLASH);

        if (is_array($kept) && ($kept['render'] ?? null) === $render && is_array($kept['flash'] ?? null)) {
            foreach ($kept['flash'] as $key => $value) {
                $session->now($key, $value);
            }

            return;
        }

        $flash = [];

        foreach ((array) $session->get('_flash.old', []) as $key) {
            if (is_string($key) && $session->has($key)) {
                $flash[$key] = $session->get($key);
            }
        }

        $session->put(self::KEPT_FLASH, ['render' => $render, 'flash' => $flash]);
    }

    /**
     * Whether the visitor is in draft mode, for `$request->draft()`.
     *
     * The renderer checked their signed cookie before saying so, and it is
     * believed here past the secret. An attribute, not the header, so a
     * visitor who sends X-Rsc-Draft to one of the app's own routes is not
     * shown what is unpublished.
     */
    public static function noteDraft(Request $request): void
    {
        $request->attributes->set(HostCallDispatcher::DRAFT_ATTRIBUTE, $request->header(HostCallDispatcher::DRAFT_HEADER) === '1');
    }

    public static function notePage(Request $request): void
    {
        $page = json_decode((string) $request->header(HostCallDispatcher::PAGE_HEADER, ''), true);

        if (! is_array($page) || ! is_string($page['url'] ?? null) || ! preg_match('#^https?://#i', $page['url'])) {
            return;
        }

        $params = array_filter(
            is_array($page['params'] ?? null) ? $page['params'] : [],
            fn (mixed $value, mixed $name): bool => is_string($name) && is_string($value),
            ARRAY_FILTER_USE_BOTH,
        );

        $request->attributes->set(HostCallDispatcher::PAGE_ATTRIBUTE, ['url' => $page['url'], 'params' => $params]);
        $request->headers->set('Referer', $page['url']);
    }

    /**
     * Close every output buffer between this response and the socket.
     *
     * Flushing only the top one hands its contents to the buffer below, and
     * php.ini's output_buffering is usually one: under FPM a line flushed
     * "the moment its call finished" waited there until 4KB had piled up, so
     * a fast read in a batch arrived with the slow one after all. The proxy
     * closes them all for the same reason.
     *
     * Not under the CLI SAPI, where there is no such buffer and whatever is
     * open belongs to something else - Octane's Swoole and RoadRunner workers
     * capture a response by buffering it, and a test runner captures output
     * the same way. Closing theirs sends the body nowhere.
     */
    public static function drainOutputBuffers(string $sapi = PHP_SAPI, int $floor = 0): void
    {
        if (in_array($sapi, ['cli', 'phpdbg'], true)) {
            return;
        }

        while (ob_get_level() > $floor) {
            ob_end_flush();
        }
    }
}
