<?php

namespace RscKit;

use BackedEnum;
use Closure;
use Error;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Illuminate\Routing\Attributes\Controllers\WithoutMiddleware;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Redirector;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Validation\ValidationException;
use LogicException;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionFunction;
use ReflectionFunctionAbstract;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionType;
use ReflectionUnionType;
use RscKit\Build\WatchedAttributes;
use RscKit\Build\WatchedSession;
use RscKit\Http\HostCallDispatcher;
use RscKit\Support\ActionManifest;
use RscKit\Support\Injected;
use RscKit\Support\RscPaths;
use RuntimeException;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Throwable;

class CallableRegistry
{
    /** What a guard is called, lower-cased as PHP compares it. */
    private const GUARDS = ['middleware', 'authorize', 'authenticated', 'can'];

    /** @var array<string, array{class-string, string}|class-string|Closure> */
    private array $callables = [];

    /** @var array<string, array{middleware: list<Closure|string>, without: list<string>, names: list<string>}> */
    private array $attributeCache = [];

    /** The page the call running now was posted from, as a request for it - see execute(). */
    private ?Request $page = null;

    /** @var array<string, bool> whether a class is a server action, by class - see isUndeclared() */
    private array $actionClasses = [];

    /** @var array<string, string|null> each action's standing, by Class::method */
    private array $standingCache = [];

    public function __construct(private Container $container) {}

    /**
     * Register a callable by name.
     *
     * @param  array{class-string, string}|class-string|Closure  $callable
     */
    public function register(string $name, array|string|Closure $callable): void
    {
        $this->callables[$name] = $callable;
    }

    /**
     * Auto-discover public methods from classes in the given directory.
     *
     * Discovered names follow the pattern: ClassName.methodName
     * Invokable classes are also registered as: ClassName
     *
     * Explicit registrations take precedence over auto-discovered names.
     */
    public function discoverFrom(string $directory): void
    {
        $this->registerDiscovered(self::discover($directory));
    }

    /**
     * Register what discovery found - freshly, or from the cached map.
     *
     * Explicit registrations still take precedence.
     *
     * @param  array<string, array{class-string, string}|class-string>  $discovered
     */
    public function registerDiscovered(array $discovered): void
    {
        foreach ($discovered as $name => $callable) {
            if (! isset($this->callables[$name])) {
                $this->callables[$name] = $callable;
            }
        }
    }

    /**
     * What a directory offers, by name, without registering any of it.
     *
     * The walk, a read and a parse of every file, and a reflection of every
     * class - which is why `rsc:cache` writes the answer down for production.
     *
     * @return array<string, array{class-string, string}|class-string>
     */
    public static function discover(string $directory): array
    {
        $discovered = [];

        foreach (ActionManifest::phpFilesUnder($directory) as $file) {
            $className = ActionManifest::classIn($file);

            if ($className === null || ! class_exists($className)) {
                continue;
            }

            $reflection = new ReflectionClass($className);

            if ($reflection->isAbstract() || $reflection->isInterface()) {
                continue;
            }

            $shortName = $reflection->getShortName();

            foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                // Magic methods are PHP's, not the app's: __call would take any name
                // and any arguments from a browser, __toString and __destruct
                // are not actions. __invoke is the one that is.
                if ($method->isStatic() || $method->isConstructor() || (str_starts_with($method->getName(), '__') && $method->getName() !== '__invoke')) {
                    continue;
                }

                $name = $method->getName() === '__invoke'
                    ? $shortName
                    : "{$shortName}.{$method->getName()}";

                if (! isset($discovered[$name])) {
                    $discovered[$name] = $method->getName() === '__invoke'
                        ? $className
                        : [$className, $method->getName()];
                }
            }
        }

        return $discovered;
    }

    /**
     * Execute a registered callable by name.
     *
     * @throws AuthenticationException
     * @throws AuthorizationException
     */
    public function execute(string $name, array $args, ?array $validate = null): mixed
    {
        if (! isset($this->callables[$name]) || $this->isUndeclared($name)) {
            throw new RuntimeException("RSC callable not found: \"{$name}\"");
        }

        $callable = $this->callables[$name];

        // The page it was posted from, as a request whose route runs this
        // callable - see RouteMiddleware::requestFor(). One for the guards,
        // the form and the models alike, so the post a policy was handed is
        // the post the method is.
        $previous = $this->page;
        $this->page = (new RouteMiddleware($this->container))->requestFor($this->postedFrom(), self::uses($callable), self::postedFields($callable, $args));

        try {
            try {
                $result = $this->run($callable, $name, $args, $validate);
            } catch (HttpResponseException $e) {
                // Laravel's way to end a request from deep inside it: the
                // response is the answer, as if the callable had returned it.
                $result = $e->getResponse();
            }

            return $this->answer($name, $result);
        } finally {
            $this->page = $previous;
        }
    }

    /**
     * Run a callable's guards as the request stands, and nothing else: no
     * form request, no validation, no method. A guard that refuses throws as
     * it would on a call; returning is a pass.
     *
     * An action with no guards - public - and an rpc() function pass: the
     * renderer calls those with the shared secret, and nobody else can.
     *
     * @throws AuthenticationException
     * @throws AuthorizationException
     */
    public function probe(string $name): void
    {
        if (! isset($this->callables[$name]) || $this->isUndeclared($name)) {
            throw new RuntimeException("RSC callable not found: \"{$name}\"");
        }

        $callable = $this->callables[$name];

        if ($callable instanceof Closure || self::standingOf($callable) !== 'guarded') {
            return;
        }

        [$class, $method] = is_array($callable) ? $callable : [$callable, '__invoke'];

        $previous = $this->page;
        $this->page = (new RouteMiddleware($this->container))->requestFor($this->postedFrom(), self::uses($callable), []);

        try {
            $this->authorize($class, $method);
        } finally {
            $this->page = $previous;
        }
    }

    /**
     * Whether $name is a server action that says neither who may call it nor
     * that anyone may: answered as a name nobody registered, so a manifest
     * gone stale since the class lost its guard is not an open door. Also an
     * action that says both, which rsc:host-manifest refuses.
     */
    public function isUndeclared(string $name): bool
    {
        $callable = $this->callables[$name] ?? null;

        if ($callable === null || $callable instanceof Closure) {
            return false;
        }

        [$class, $method] = is_array($callable) ? $callable : [$callable, '__invoke'];

        // A bare container - no app around it - has no actions directory.
        if (! ($this->actionClasses[$class] ??= $this->container->bound('config') && self::isActionClass($class))) {
            return false;
        }

        $key = "{$class}::{$method}";

        if (! array_key_exists($key, $this->standingCache)) {
            try {
                $this->standingCache[$key] = self::standingOf($callable);
            } catch (LogicException) {
                $this->standingCache[$key] = null;
            }
        }

        return $this->standingCache[$key] === null;
    }

    /** Whether a class is written under the actions directory: a server action, not an rpc() class. */
    public static function isActionClass(string $class): bool
    {
        $directory = RscPaths::actions();
        $file = class_exists($class) ? (new ReflectionClass($class))->getFileName() : false;

        if ($directory === '' || $file === false || ($root = realpath($directory)) === false) {
            return false;
        }

        return str_starts_with((string) realpath($file), $root.DIRECTORY_SEPARATOR);
    }

    /**
     * Who may call an action: "guarded" when a guard applies to it - its
     * class's, a parent's or its own, less what it goes without - "public"
     * when it says #[PublicAction], null when it says neither.
     *
     * @param  array{class-string, string}|class-string  $callable
     *
     * @throws LogicException both at once
     */
    public static function standingOf(array|string $callable): ?string
    {
        [$class, $method] = is_array($callable) ? $callable : [$callable, '__invoke'];

        $attrs = self::resolveAttributes($class, $method);
        $guarded = array_filter(
            $attrs['middleware'],
            fn (Closure|string $m): bool => ! is_string($m)
                || (! in_array($m, $attrs['without'], true) && ! in_array(strtok($m, ':'), $attrs['without'], true)),
        ) !== [];

        $reflection = new ReflectionClass($class);
        $public = $reflection->getAttributes(PublicAction::class) !== []
            || ($reflection->hasMethod($method) && $reflection->getMethod($method)->getAttributes(PublicAction::class) !== []);

        if ($guarded && $public) {
            throw new LogicException(sprintf(
                '%s is guarded (%s) and says #[PublicAction]. Say which one you mean: remove the guard, or #[PublicAction].',
                self::displayName($class, $method),
                implode(', ', $attrs['names']),
            ));
        }

        return match (true) {
            $guarded => 'guarded',
            $public => 'public',
            default => null,
        };
    }

    /**
     * Every action's standing, and every action that has none or reads
     * input nothing checks - for rsc:host-manifest to write, or to fail on,
     * in the words the engine's build uses.
     *
     * @param  array<string, array{class-string, string}|class-string|Closure>  $actions  by name
     * @return array{standings: array<string, string>, problems: list<string>}
     */
    public static function audit(array $actions): array
    {
        $standings = [];
        $undeclared = [];
        $problems = [];

        foreach ($actions as $name => $callable) {
            if ($callable instanceof Closure) {
                continue;
            }

            [$class, $method] = is_array($callable) ? $callable : [$callable, '__invoke'];

            try {
                $standing = self::standingOf($callable);
            } catch (LogicException $e) {
                $problems[] = $e->getMessage();

                continue;
            }

            if ($standing === null) {
                $undeclared[] = '  '.self::displayName($class, $method)." ({$name})";
            } else {
                $standings[$name] = $standing;
            }

            foreach ((new ReflectionMethod($class, $method))->getParameters() as $param) {
                if (! self::checkable($param)) {
                    $problems[] = sprintf(
                        '%s takes $%s as %s, which nothing checks. An action\'s input is checked from its declaration: '
                        .'a FormRequest, a scalar or a backed enum, a model bound from the page, or a class the container makes. '
                        .'An array comes through a FormRequest\'s rules().',
                        self::displayName($class, $method),
                        $param->getName(),
                        $param->getType() === null ? 'no type' : (string) $param->getType(),
                    );
                }
            }
        }

        if ($undeclared !== []) {
            array_unshift($problems, count($undeclared).' server action(s) say neither who may call them nor that anyone may:'."\n"
                .implode("\n", $undeclared)."\n"
                .'Every action is a public endpoint. Guard it - #[Middleware(\'auth\')], #[Authorize(...)] on the method or the class - '
                .'or say #[PublicAction] (RscKit\PublicAction) if anyone may call it.');
        }

        ksort($standings);

        return ['standings' => $standings, 'problems' => $problems];
    }

    /**
     * Whether a parameter's value is checked by its declaration: a form
     * request's rules, a scalar's or an enum's type, a model's binding, or
     * the container's making. A request is the call's own, read by a
     * method that checks it itself - logout(Request $request).
     */
    private static function checkable(ReflectionParameter $param): bool
    {
        if (Injected::is($param)) {
            return true;
        }

        $check = function (?ReflectionType $type) use (&$check): bool {
            if ($type instanceof ReflectionUnionType) {
                foreach ($type->getTypes() as $member) {
                    if (! $check($member)) {
                        return false;
                    }
                }

                return true;
            }

            if (! $type instanceof ReflectionNamedType) {
                return false;
            }

            $name = $type->getName();

            if ($type->isBuiltin()) {
                return in_array($name, ['int', 'string', 'bool', 'float', 'null', 'true', 'false'], true);
            }

            return is_a($name, Request::class, true)
                || is_subclass_of($name, BackedEnum::class)
                || is_subclass_of($name, Model::class);
        };

        return $check($param->getType());
    }

    private static function displayName(string $class, string $method): string
    {
        return $method === '__invoke' ? $class : "{$class}::{$method}()";
    }

    /**
     * What a controller's return would have meant, for a callable that
     * returned one.
     *
     * redirect(), to_route() and back() are performed as a guard's redirect
     * is, and a Responsable - Fortify's LoginResponse - is asked what it is
     * first. Left alone, a RedirectResponse was serialised as an object of
     * headers and the visitor stayed where they were, with nothing said.
     *
     * @throws HttpResponseException a redirect
     */
    private function answer(string $name, mixed $result): mixed
    {
        if ($result instanceof Responsable) {
            $result = $result->toResponse($this->container->make('request'));
        }

        if (! $result instanceof SymfonyResponse) {
            return $result;
        }

        // A response an exception was rendered into is that exception. Laravel's
        // routing pipeline catches what its pipes throw and renders it - which
        // is how Fortify's login answers a wrong password: back(), the errors
        // flashed. Performed, that redirect is a form that reloads in silence;
        // rethrown, it is the 422 with its fields that it was.
        if (isset($result->exception) && $result->exception instanceof Throwable) {
            throw $result->exception;
        }

        // back()->withErrors() is Laravel's other way to say a form was
        // invalid, and Fortify's password reset says it so. The errors are
        // the answer - a 422 under their fields - and the flash is taken
        // back, or they would turn up on whatever page came next.
        if ($result instanceof RedirectResponse && ($errors = $this->flashedErrors($result)) !== null) {
            throw ValidationException::withMessages($errors);
        }

        if ($result->isRedirect() && $result->headers->has('Location')) {
            throw new HttpResponseException($result);
        }

        if ($result instanceof JsonResponse) {
            $data = $result->getData(true);

            // A controller that answers a JSON 429 or 403 refused, and its
            // data read as the action's result said it had worked.
            if ($result->getStatusCode() >= 400) {
                abort(
                    $result->getStatusCode(),
                    is_array($data) && is_string($data['message'] ?? null) ? $data['message'] : '',
                    $result->headers->has('Retry-After') ? ['Retry-After' => $result->headers->get('Retry-After')] : [],
                );
            }

            return $data;
        }

        throw new LogicException(sprintf(
            '[%s] answered with a %s. A callable returns data, or a redirect; a page renders the rest.',
            $name,
            $result::class,
        ));
    }

    /**
     * The errors a redirect flashed during this call, taken out of the
     * session with the input flashed beside them; null when it flashed none.
     *
     * @return array<string, list<string>>|null
     */
    private function flashedErrors(RedirectResponse $response): ?array
    {
        $session = $response->getSession();

        // A build's session is nobody's, and looking would say the call
        // needs a visitor. Flashing errors there would have said so already.
        if ($session === null || $session instanceof WatchedSession) {
            return null;
        }

        if (! in_array('errors', $session->get('_flash.new', []), true)) {
            return null;
        }

        $bag = $session->get('errors');

        if (! $bag instanceof ViewErrorBag || $bag->getBag('default')->isEmpty()) {
            return null;
        }

        $session->forget(['errors', '_old_input']);
        $session->put('_flash.new', array_values(array_diff($session->get('_flash.new', []), ['errors', '_old_input'])));

        return $bag->getBag('default')->getMessages();
    }

    /**
     * What a route that runs this callable says it runs.
     *
     * @param  array{class-string, string}|class-string|Closure  $callable
     */
    private static function uses(array|string|Closure $callable): string|Closure
    {
        return match (true) {
            $callable instanceof Closure => $callable,
            is_array($callable) => $callable[0].'@'.$callable[1],
            default => $callable.'@__invoke',
        };
    }

    /**
     * @param  array{class-string, string}|class-string|Closure  $callable
     *
     * @throws AuthenticationException
     * @throws AuthorizationException
     */
    private function run(array|string|Closure $callable, string $name, array $args, ?array $validate): mixed
    {
        // Checked, not run - Laravel's Precognition. Everything up to the
        // call happens as it would: the attributes' guards, then the form
        // request's authorize() and rules, filtered to the fields named.
        // Then nothing: a null result is the fields passing, and a refusal
        // is the ValidationException it always was.
        if ($validate !== null) {
            if (! self::validatesEarly($callable)) {
                throw new RuntimeException("\"{$name}\" takes no form request, so it cannot be checked without running.");
            }

            if (is_string($callable)) {
                $this->authorize($callable, '__invoke', $validate);
                $this->resolveFormRequest(new ReflectionMethod($callable, '__invoke'), $args, $validate);
            } elseif (is_array($callable)) {
                $this->authorize($callable[0], $callable[1], $validate);
                $this->resolveFormRequest(new ReflectionMethod($callable[0], $callable[1]), $args, $validate);
            } else {
                $this->resolveFormRequest(new ReflectionFunction($callable), $args, $validate);
            }

            return null;
        }

        if ($callable instanceof Closure) {
            return $callable(...$this->arguments(new ReflectionFunction($callable), $args));
        }

        if (is_string($callable)) {
            $this->authorize($callable, '__invoke');
            $instance = $this->resolveInstance($callable);
            $args = $this->arguments(new ReflectionMethod($callable, '__invoke'), $args);

            return $instance(...$args);
        }

        if (is_array($callable)) {
            [$class, $method] = $callable;
            $this->authorize($class, $method);
            $instance = $this->resolveInstance($class);
            $args = $this->arguments(new ReflectionMethod($class, $method), $args);

            return $instance->{$method}(...$args);
        }

        throw new RuntimeException("Invalid callable configuration for \"{$name}\"");
    }

    /**
     * Whether a callable can be checked without running: the first argument it
     * takes is a form request, which is where its validation is. Validation
     * written inside the method runs only by running it.
     *
     * @param  array{class-string, string}|class-string|Closure  $callable
     */
    public static function validatesEarly(array|string|Closure $callable): bool
    {
        return self::formRequestOf($callable) !== null;
    }

    /**
     * The form request a callable takes first, or null when it takes none.
     *
     * @param  array{class-string, string}|class-string|Closure  $callable
     * @return class-string<FormRequest>|null
     */
    public static function formRequestOf(array|string|Closure $callable): ?string
    {
        try {
            $reflection = match (true) {
                $callable instanceof Closure => new ReflectionFunction($callable),
                is_string($callable) => new ReflectionMethod($callable, '__invoke'),
                default => new ReflectionMethod($callable[0], $callable[1]),
            };
        } catch (\ReflectionException) {
            return null;
        }

        $type = (Injected::leaves($reflection)[0] ?? null)?->getType();

        return $type instanceof ReflectionNamedType
            && ! $type->isBuiltin()
            && is_subclass_of($type->getName(), FormRequest::class)
            ? $type->getName()
            : null;
    }

    /**
     * The names of the registered callables that can be checked without
     * running - see validatesEarly().
     *
     * @param  array<string, array{class-string, string}|class-string|Closure>  $callables
     * @return list<string>
     */
    public static function validating(array $callables): array
    {
        $names = array_keys(array_filter($callables, self::validatesEarly(...)));

        sort($names);

        return $names;
    }

    /**
     * What a callable asks of a visitor before it runs, or null when nothing:
     * a guard on its class or method, or a form request, which is what a
     * visitor typed. For the build, which has nobody to ask.
     */
    public function asksFor(string $name): ?string
    {
        $callable = $this->callables[$name] ?? null;

        if ($callable === null) {
            return null;
        }

        if (self::validatesEarly($callable)) {
            return 'a form';
        }

        if ($callable instanceof Closure) {
            return null;
        }

        [$class, $method] = is_array($callable) ? $callable : [$callable, '__invoke'];
        $attrs = $this->resolveAttributes($class, $method);

        return $attrs['names'] === [] ? null : "#[{$attrs['names'][0]}]";
    }

    /**
     * The fields a form posted, when the callable takes them as a request:
     * the input its guards read, as they would on the form's own post.
     *
     * @param  array<int, mixed>  $args
     * @return array<array-key, mixed>
     */
    private static function postedFields(array|string|Closure $callable, array $args): array
    {
        if (! is_array($args[0] ?? null)) {
            return [];
        }

        $reflection = match (true) {
            $callable instanceof Closure => new ReflectionFunction($callable),
            is_string($callable) => new ReflectionMethod($callable, '__invoke'),
            default => new ReflectionMethod($callable[0], $callable[1]),
        };

        $type = (Injected::leaves($reflection)[0] ?? null)?->getType();

        return $type instanceof ReflectionNamedType && is_a($type->getName(), Request::class, true) ? $args[0] : [];
    }

    /**
     * Run authorization checks declared via attributes on the class and method.
     *
     * @throws AuthenticationException
     * @throws AuthorizationException
     */
    /**
     * @param  list<string>|null  $validate  the fields a check names, or null for a run
     */
    private function authorize(string $class, string $method, ?array $validate = null): void
    {
        $cacheKey = "{$class}::{$method}";

        if (! isset($this->attributeCache[$cacheKey])) {
            $this->attributeCache[$cacheKey] = self::resolveAttributes($class, $method);
        }

        $attrs = $this->attributeCache[$cacheKey];

        $this->runMiddleware($attrs['middleware'], $attrs['without'], $validate);
    }

    /**
     * The guards on a class, every parent of it, and the method.
     *
     * PHP's getAttributes() reads one class only, so a guard on an abstract
     * AdminAction guarded nothing that extended it - and the methods it
     * guarded are inherited, which is how they were discovered in the first
     * place. It also matches a name exactly unless told otherwise, and
     * Laravel's #[Authorize] extends #[Middleware]: read by name, it was no
     * guard at all and the method ran for anyone.
     *
     * Laravel's own are read as its router reads them on a controller: the
     * parent's first, then the class's, then the method's, with `only` and
     * `except`.
     *
     * @return array{middleware: list<Closure|string>, without: list<string>, names: list<string>}
     *
     * @throws LogicException
     */
    private static function resolveAttributes(string $class, string $method): array
    {
        $sources = self::guardSources($class, $method);

        if ($dead = self::deadGuard($sources)) {
            throw new LogicException($dead);
        }

        /**
         * @template T of object
         *
         * @param  class-string<T>  $attribute
         * @return list<T>
         */
        $read = fn (string $attribute): array => array_map(
            fn (ReflectionAttribute $a): object => $a->newInstance(),
            array_merge(...array_map(
                fn (ReflectionClass|ReflectionMethod $source): array => $source->getAttributes($attribute, ReflectionAttribute::IS_INSTANCEOF),
                $sources,
            )),
        );

        $applies = fn (Middleware|WithoutMiddleware $a): bool => ! Route::methodExcludedByOptions(
            $method, ['only' => $a->only, 'except' => $a->except],
        );

        $guards = array_values(array_filter($read(Middleware::class), $applies));

        // Named middleware once each - a class and its parent both saying
        // 'auth' is one guard. A closure is its own; array_unique would have
        // to turn it into a string to compare it, and cannot.
        $middleware = array_map(fn (Middleware $a): Closure|string => $a->middleware, $guards);
        $named = array_unique(array_filter($middleware, 'is_string'));

        return [
            'middleware' => array_values(array_filter(
                $middleware,
                fn (Closure|string $m, int $i) => ! is_string($m) || isset($named[$i]),
                ARRAY_FILTER_USE_BOTH,
            )),
            'without' => array_values(array_map(
                fn (WithoutMiddleware $a): string => $a->middleware,
                array_filter($read(WithoutMiddleware::class), $applies),
            )),
            'names' => array_map(fn (object $a): string => class_basename($a), $guards),
        ];
    }

    /**
     * Where a callable's guards are written, outermost first: the furthest
     * parent, down to the class, then the method.
     *
     * @param  class-string  $class
     * @return list<ReflectionClass<object>|ReflectionMethod>
     */
    private static function guardSources(string $class, string $method): array
    {
        $refClass = new ReflectionClass($class);
        $sources = [];

        for ($c = $refClass; $c !== false; $c = $c->getParentClass()) {
            array_unshift($sources, $c);
        }

        if ($refClass->hasMethod($method)) {
            $sources[] = $refClass->getMethod($method);
        }

        return $sources;
    }

    /**
     * The guard among these that guards nothing, as a sentence, or null.
     *
     * PHP says nothing about an attribute until it is made. One whose `use`
     * was forgotten, or names Illuminate\Routing\Controllers\Middleware,
     * which is no attribute, or is the #[Authenticated] or #[Can] this package
     * had before it read Laravel's, would leave the method open to anyone, so
     * the call is refused instead.
     *
     * @param  list<ReflectionClass<object>|ReflectionMethod>  $sources
     */
    private static function deadGuard(array $sources): ?string
    {
        foreach ($sources as $source) {
            foreach ($source->getAttributes() as $attribute) {
                if (! in_array(strtolower(class_basename($attribute->getName())), self::GUARDS, true)) {
                    continue;
                }

                try {
                    $attribute->newInstance();
                } catch (Error $e) {
                    return sprintf(
                        '%s is guarded by #[%s], which guards nothing: %s. It would be open to anyone. '
                        .'Use Illuminate\Routing\Attributes\Controllers\Middleware, as #[Middleware(\'auth\')], or Authorize.',
                        $source instanceof ReflectionMethod ? "{$source->class}::{$source->name}()" : $source->name,
                        $attribute->getName(),
                        $e->getMessage(),
                    );
                }
            }
        }

        return null;
    }

    /**
     * Every guard that guards nothing, for the build to fail on before a
     * visitor's call does.
     *
     * @param  array<string, array{class-string, string}|class-string|Closure>  $callables
     * @return list<string>
     */
    public static function deadGuards(array $callables): array
    {
        $dead = [];

        foreach ($callables as $callable) {
            if (! $callable instanceof Closure) {
                [$class, $method] = is_array($callable) ? $callable : [$callable, '__invoke'];
                $dead[] = self::deadGuard(self::guardSources($class, $method));
            }
        }

        return array_values(array_unique(array_filter($dead)));
    }

    /**
     * Run a callable's middleware as a route's: an alias made its class, a
     * group its members, sorted by Laravel's priority - so `auth` has chosen
     * the guard before a policy asks who it is - and less what the class or
     * method goes without.
     *
     * @param  list<Closure|string>  $middleware
     * @param  list<string>  $without
     * @param  list<string>|null  $validate  the fields a check names, or null for a run
     */
    private function runMiddleware(array $middleware, array $without, ?array $validate = null): void
    {
        // The page's params bound as a route's are: Laravel's own middleware,
        // in the place its priority gives it among the guards.
        if ($this->page !== null && $this->page->route()->parameters() !== []) {
            $middleware[] = SubstituteBindings::class;
        }

        if ($middleware === []) {
            return;
        }

        $resolved = $this->container->make(Router::class)->resolveMiddleware($middleware, $without);

        // Against the page the action was posted from, when the renderer
        // said which: `signed` checks the link the visitor followed to it,
        // not this endpoint's url, and `can:update,post` finds {post}.
        $request = $this->page ?? $this->container->make('request');

        // A check is precognitive before the guards run, not only once the
        // form request is built: a limiter that can't tell a field checked
        // on blur from a submit counted every one, and a form of four fields
        // spent a throttle:5,1 before it was sent. The guards still run - a
        // check skipping them would be an unthrottled way to ask a rule like
        // unique:users,email - but they can tell, as on a Laravel route.
        // Marked for the guards only: the request is shared.
        $restore = $validate === null ? null : $this->markPrecognitive($request, $validate);

        try {
            (new RouteMiddleware($this->container))->throughRequest($resolved, $request);
        } catch (RouteNotFoundException $e) {
            // `auth` asks for route('login') before it refuses, to have
            // somewhere to send the guest. A call sends nobody anywhere: it
            // answers 401, so an app with no such route still refuses as one.
            if (! str_contains($e->getMessage(), '[login]')) {
                throw $e;
            }

            throw new AuthenticationException;
        } finally {
            if ($restore !== null) {
                $restore();
            }
        }
    }

    /**
     * Mark a request as a check of these fields, as Laravel's
     * HandlePrecognitiveRequests does, and hand back what undoes it.
     *
     * @param  list<string>  $validate
     * @return Closure(): void
     */
    private function markPrecognitive(Request $request, array $validate): Closure
    {
        $attribute = $request->attributes->get('precognitive');
        $headers = [
            'Precognition' => $request->headers->get('Precognition'),
            'Precognition-Validate-Only' => $request->headers->get('Precognition-Validate-Only'),
        ];

        $request->attributes->set('precognitive', true);
        $request->headers->set('Precognition', 'true');

        if ($validate !== []) {
            $request->headers->set('Precognition-Validate-Only', implode(',', $validate));
        }

        return function () use ($request, $attribute, $headers): void {
            $attribute === null
                ? $request->attributes->remove('precognitive')
                : $request->attributes->set('precognitive', $attribute);

            foreach ($headers as $name => $value) {
                $value === null ? $request->headers->remove($name) : $request->headers->set($name, $value);
            }
        };
    }

    /**
     * The page the call running now was posted from, or null - see
     * HostCallController::notePage().
     *
     * @return array{url: string, params: array<string, string>}|null
     */
    private function postedFrom(): ?array
    {
        $attributes = $this->container->bound('request') ? $this->container->make('request')->attributes : null;

        // A build asks as nobody, from no page - and its request notes every
        // attribute read as the call needing a visitor.
        if ($attributes === null || $attributes instanceof WatchedAttributes) {
            return null;
        }

        $page = $attributes->get(HostCallDispatcher::PAGE_ATTRIBUTE);

        return is_array($page) ? $page : null;
    }

    public function hasCallables(): bool
    {
        return $this->callables !== [];
    }

    /**
     * Every callable, by name: what the manifest describes the types of.
     *
     * @return array<string, array{class-string, string}|class-string|Closure>
     */
    public function all(): array
    {
        return $this->callables;
    }

    /**
     * @return array<string>
     */
    public function names(): array
    {
        return array_keys($this->callables);
    }

    /**
     * Everything the callable takes: the call's arguments, its form request
     * validated first, then what the container makes. A refused form makes
     * nothing.
     *
     * @param  array<int, mixed>  $args
     * @return array<int, mixed>
     */
    private function arguments(ReflectionFunctionAbstract $callable, array $args): array
    {
        // A closure has no attributes, so nothing above bound its page.
        if ($callable instanceof ReflectionFunction) {
            $this->runMiddleware([], []);
        }

        return Injected::fill($callable, $this->resolveFormRequest($callable, $args), $this->container, $this->pageParams());
    }

    /**
     * The page's route params, bound once its guards have run: the model a
     * `can:update,post` was handed is the `Post $post` the method takes.
     *
     * @return array<string, mixed>
     */
    private function pageParams(): array
    {
        return $this->page?->route()?->parameters() ?? [];
    }

    /**
     * If the first argument the callable takes is a FormRequest, build one
     * from this call's args and validate it, as Laravel would on a route. A
     * plain Request is built the same way and not validated.
     *
     * What follows the form is passed on, and is the request's route
     * parameters by the method's own names: a panel's update(values, id)
     * reaches update(UpdateProductRequest $request, string $product), and the
     * rules read $this->route('product') - Rule::unique()->ignore() - as they
     * would on PUT /products/{product}.
     *
     * @param  array<int|string, mixed>  $args
     * @return array<int, mixed>
     */
    private function resolveFormRequest(ReflectionFunctionAbstract $callable, array $args, ?array $validate = null): array
    {
        $params = Injected::leaves($callable);

        if ($params === []) {
            return $args;
        }

        $firstParam = $params[0];
        $type = $firstParam->getType();

        if (! $type instanceof ReflectionNamedType || $type->isBuiltin()) {
            return $args;
        }

        $typeName = $type->getName();
        $form = is_subclass_of($typeName, FormRequest::class);

        // logout(Request $request), as a controller's: the call's own request,
        // the form's fields its input. Never the endpoint's, whose input is
        // the envelope: $request->input('email') answered nothing.
        if (! $form && ! is_a($typeName, Request::class, true)) {
            return $args;
        }

        $data = isset($args[0]) && is_array($args[0]) ? $args[0] : $args;
        $rest = isset($args[0]) && is_array($args[0]) ? array_slice(array_values($args), 1) : [];

        // A request of its own, carrying this call's arguments and nothing
        // else. The request the endpoint received is the host call's: its
        // body is the envelope, so all() answered with "function", "args"
        // and "calls" beside the form's fields, and merging into it meant a
        // batch's second call validated with whatever the first one sent.
        // The session, the user and the route come across with the copy.
        $callRequest = $this->container->make('request')->duplicate([], $data);
        $callRequest->setJson(new InputBag($data));

        // What the guards put on the request is the method's too, as on a
        // route: a middleware that found the team hands it on as an
        // attribute. They ran against the page's request, not this one, and
        // the method looked it up again.
        if ($this->page !== null) {
            $callRequest->attributes->add($this->page->attributes->all());
        }

        // The page's params first, then the method's own arguments by name:
        // posted from /verify-email/{id}/{hash}, EmailVerificationRequest's
        // $this->route('id') is the page's, as on Laravel's own route.
        $page = $this->pageParams();

        if ($rest !== [] || $page !== []) {
            $this->routeTo($callRequest, array_slice($params, 1), $rest, $page);
        }

        if (! $form) {
            return [$typeName === Request::class ? $callRequest : $typeName::createFrom($callRequest), ...$rest];
        }

        // Built and filled here rather than made by the container, which
        // would fill it from the shared request and validate that before
        // this one could be handed over. The rest is what Laravel does to a
        // form request it resolves: authorize(), then rules().
        // A check is a precognitive request, as Laravel's own middleware
        // marks one: the form request filters its rules to the fields named
        // and answers 204 when they pass, and a rules() that asks
        // isPrecognitive() is answered truthfully. No fields named is every
        // rule, as a precognitive request with no Validate-Only header is.
        if ($validate !== null) {
            $callRequest->attributes->set('precognitive', true);
            $callRequest->headers->set('Precognition', 'true');

            if ($validate !== []) {
                $callRequest->headers->set('Precognition-Validate-Only', implode(',', $validate));
            }
        }

        $formRequest = FormRequest::createFrom($callRequest, $this->container->build($typeName));
        $formRequest->setContainer($this->container)->setRedirector($this->container->make(Redirector::class));

        try {
            $formRequest->validateResolved();
        } catch (HttpException $e) {
            // Precognition's way of saying the fields passed: abort(204)
            // from the validator's after hook. Here it is a null result.
            if ($validate !== null && $e->getStatusCode() === 204) {
                return [$formRequest, ...$rest];
            }

            throw $e;
        }

        return [$formRequest, ...$rest];
    }

    /**
     * A route carrying the arguments after the form, named as the method
     * names them, with the app's explicit bindings applied: Route::model()
     * makes $this->route('product') the model, as on its own route.
     *
     * @param  array<int, ReflectionParameter>  $params
     * @param  array<int, mixed>  $values
     * @param  array<string, string>  $page  the params of the page it was posted from, under the method's own
     */
    private function routeTo(Request $request, array $params, array $values, array $page = []): void
    {
        $router = $this->container->make(Router::class);
        $route = new Route(['POST'], $request->path(), fn () => null);
        $route->setRouter($router)->setContainer($this->container);
        $route->bind($request);

        foreach ($params as $index => $param) {
            if (array_key_exists($index, $values) && is_scalar($values[$index])) {
                $route->setParameter($param->getName(), (string) $values[$index]);
            }
        }

        $request->setRouteResolver(fn () => $route);
        $router->substituteBindings($route);

        // After binding, since they are bound already: a model handed to an
        // explicit binder again is looked up by itself. The method's own win.
        foreach ($page as $name => $value) {
            if (! $route->hasParameter($name)) {
                $route->setParameter($name, $value);
            }
        }
    }

    /**
     * Resolve the class for this call.
     *
     * Deliberately not cached. This registry is a singleton, and under a
     * persistent runtime — Octane with FrankenPHP, say — a singleton outlives
     * the request that first populated it. A cached instance whose constructor
     * took the Request, the authenticated user, or anything else request-shaped
     * would then be handed to every later request the worker serves, including
     * other people's. Under PHP-FPM the same cache is per-request and saves
     * approximately nothing, so there is no trade here to weigh.
     */
    private function resolveInstance(string $class): object
    {
        return $this->container->make($class);
    }
}
