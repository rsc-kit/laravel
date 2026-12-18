<?php

namespace RscKit\Http;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * A server action posted to its page's url reaches that page's renderer, not
 * whatever the application routes there for POST.
 *
 * From core 0.58 an action is posted to the url of the page that called it,
 * so the page's middleware and anything guarding that url in front of the
 * app guard the action too. Pages are registered for GET and HEAD, and
 * Laravel keeps one route per method and url - so where the application also
 * routes POST, the action went there. Fortify routes POST /login, /register
 * and the rest whether or not it draws views, and the starter kit's login
 * form posted its action to Fortify's controller instead of the renderer.
 *
 * Decided before routing, and only for a post the engine marked as an
 * action - the X-RSC-Action header, or React's $ACTION_ID_ / $ACTION_REF_
 * field when the form went without JavaScript - at a url whose page is the
 * renderer's. Every other POST is routed as it always was, so Fortify still
 * answers whatever else posts to it.
 */
final class ActionsReachTheirPage
{
    public function __construct(private Router $router) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->getMethod() !== 'POST' || ! self::isAction($request)) {
            return $next($request);
        }

        $page = $this->pageAt($request);

        if ($page === null) {
            return $next($request);
        }

        // As the router would have run it, had the page been the route for
        // POST: the route is current, its middleware runs - the web group,
        // as for every page - and RouteMatched is dispatched.
        return (function () use ($request, $page) {
            /** @var Router $this */
            $this->currentRequest = $request;
            $this->current = $page;
            $page->setContainer($this->container);
            $this->container->instance(Route::class, $page);

            return $this->runRoute($request, $page);
        })->call($this->router);
    }

    private static function isAction(Request $request): bool
    {
        if ($request->headers->has('X-RSC-Action')) {
            return true;
        }

        foreach ($request->request->keys() as $key) {
            if (str_starts_with((string) $key, '$ACTION_ID_') || str_starts_with((string) $key, '$ACTION_REF_')) {
                return true;
            }
        }

        return false;
    }

    /**
     * The renderer's page at this url, if the url is one: what a GET of it
     * would match. A url the application answers itself - a dynamic page's
     * pattern covers it, but the app's own route won - is not a page, and no
     * page there ever called an action.
     */
    private function pageAt(Request $request): ?Route
    {
        $get = $request->duplicate();
        $get->setMethod('GET');

        try {
            $route = $this->router->getRoutes()->match($get);
        } catch (HttpExceptionInterface) {
            return null;
        }

        if ($route->isFallback || $route->getControllerClass() !== RendererProxy::class) {
            return null;
        }

        return $route->bind($request);
    }
}
