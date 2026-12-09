<?php

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use RscKit\CallableRegistry;
use RscKit\Http\HostCallDispatcher;
use RscKit\Revalidation;
use RscKit\RscKitServiceProvider;
use RscTestDeclared\Both;
use RscTestDeclared\Contact;
use RscTestDeclared\Newsletter;
use RscTestDeclared\Orders;
use RscTestDeclared\Subscribe;
use RscTestDeclared\Unchecked;

/**
 * Every server action says who may call it: a guard, or #[PublicAction]. One
 * that says neither is refused by rsc:host-manifest and answered as unknown,
 * and a probe runs an action's guards and nothing else.
 */
require_once dirname(__DIR__).'/fixtures/declared-actions/Declared.php';

function declared(): HostCallDispatcher
{
    $registry = new CallableRegistry(app());

    $registry->register('Orders.create', [Orders::class, 'create']);
    $registry->register('Orders.peek', [Orders::class, 'peek']);
    $registry->register('Newsletter.join', [Newsletter::class, 'join']);
    $registry->register('Newsletter.helper', [Newsletter::class, 'helper']);
    $registry->register('Orders.recent', fn (): array => [1, 2]);

    return new HostCallDispatcher($registry, app(Revalidation::class), 's3cret');
}

beforeEach(function () {
    app(Kernel::class);
    app()->instance('request', Request::create('/__rsc/host-call', 'POST'));
    config()->set('rsc.actions_dir', dirname(__DIR__).'/fixtures/declared-actions');
    Cache::put('declared.ran', 0);
});

describe('standings', function () {
    it('reads a guard as guarded, #[PublicAction] as public, and neither as nothing', function (array $callable, ?string $standing) {
        expect(CallableRegistry::standingOf($callable))->toBe($standing);
    })->with([
        'a guard on the class' => [[Orders::class, 'create'], 'guarded'],
        '#[Authorize] on the method' => [[Newsletter::class, 'export'], 'guarded'],
        '#[PublicAction] on the method' => [[Newsletter::class, 'join'], 'public'],
        '#[PublicAction] on the class' => [[Contact::class, 'send'], 'public'],
        'a public helper beside them' => [[Newsletter::class, 'helper'], null],
        'the only guard gone without' => [[Orders::class, 'peek'], null],
        'a parent\'s #[PublicAction]' => [[Subscribe::class, 'send'], null],
    ]);

    it('refuses a guard and #[PublicAction] on the same action', function () {
        expect(fn () => CallableRegistry::standingOf([Both::class, 'save']))
            ->toThrow(LogicException::class, 'Say which one you mean');
    });

    it('names every undeclared action, and every input nothing checks', function () {
        $audit = CallableRegistry::audit([
            'Orders.create' => [Orders::class, 'create'],
            'Orders.cancel' => [Orders::class, 'cancel'],
            'Newsletter.join' => [Newsletter::class, 'join'],
            'Newsletter.helper' => [Newsletter::class, 'helper'],
            'Subscribe.send' => [Subscribe::class, 'send'],
            'Both.save' => [Both::class, 'save'],
        ]);

        expect($audit['standings'])->toBe(['Newsletter.join' => 'public', 'Orders.cancel' => 'guarded', 'Orders.create' => 'guarded'])
            ->and($audit['problems'][0])
            ->toContain('2 server action(s) say neither')
            ->toContain('RscTestDeclared\Newsletter::helper() (Newsletter.helper)')
            ->toContain('RscTestDeclared\Subscribe::send() (Subscribe.send)')
            ->toContain('#[PublicAction]')
            ->and($audit['problems'][1])->toContain('Both::save()');
    });

    it('refuses input nothing checks, and takes what is checked', function (string $method, array $refused) {
        $problems = CallableRegistry::audit(["Unchecked.{$method}" => [Unchecked::class, $method]])['problems'];

        expect(count($problems))->toBe(count($refused));

        foreach ($refused as $i => $words) {
            expect($problems[$i])->toContain($words)->toContain('which nothing checks');
        }
    })->with([
        'no type' => ['untyped', ['$value as no type']],
        'mixed' => ['anything', ['$value as mixed']],
        'an array' => ['list', ['$ids as array']],
        'object' => ['thing', ['$value as object']],
        'a union with an array in it' => ['union', ['$value as array|int']],
        'scalars and a union of them' => ['scalars', []],
    ]);

    it('takes a form request, scalars, an enum, a request and a service', function () {
        expect(CallableRegistry::audit(['Orders.cancel' => [Orders::class, 'cancel']])['problems'])->toBe([]);
    });
});

describe('an undeclared action', function () {
    it('is answered as a name nobody registered, and does not run', function () {
        expect(declared()->dispatch(['function' => 'Newsletter.helper', 'args' => []]))
            ->toBe(['status' => 404, 'reply' => ['error' => 'No host function named "Newsletter.helper".']])
            ->and(Cache::get('declared.ran'))->toBe(0);
    });

    it('is not an rpc() function, which has no standing', function () {
        expect(declared()->dispatch(['function' => 'Orders.recent', 'args' => []])['reply'])->toBe(['result' => [1, 2]]);
    });
});

describe('a probe', function () {
    it('refuses a stranger as the guard would, and runs nothing', function () {
        expect(declared()->dispatch(['function' => 'Orders.create', 'args' => [], 'probe' => true]))
            ->toBe(['status' => 401, 'reply' => ['unauthenticated' => true, 'error' => 'Unauthenticated.']])
            ->and(Cache::get('declared.ran'))->toBe(0);
    });

    it('passes a caller the guards let through, without validating or running', function () {
        auth()->setUser((new User)->forceFill(['id' => 1]));

        // No arguments, and the form request requires a name: a probe that
        // validated would answer 422.
        expect(declared()->dispatch(['function' => 'Orders.create', 'args' => [], 'probe' => true]))
            ->toBe(['status' => 200, 'reply' => ['probe' => 'passed']])
            ->and(Cache::get('declared.ran'))->toBe(0);
    });

    it('passes a public action and an rpc() function', function (string $name) {
        expect(declared()->dispatch(['function' => $name, 'args' => [], 'probe' => true]))
            ->toBe(['status' => 200, 'reply' => ['probe' => 'passed']]);
    })->with(['Newsletter.join', 'Orders.recent']);

    it('of an undeclared action is a 404', function () {
        expect(declared()->dispatch(['function' => 'Newsletter.helper', 'args' => [], 'probe' => true])['status'])->toBe(404);
    });

    it('is never batched', function () {
        $answer = declared()->dispatch(['calls' => [['function' => 'Newsletter.join', 'args' => [], 'probe' => true]]]);

        expect(json_encode($answer))->toContain('A probe is sent alone, never in a batch.');
    });
});

describe('rsc:host-manifest', function () {
    beforeEach(function () {
        $this->dir = sys_get_temp_dir().'/rsc-declared-'.uniqid();
        File::ensureDirectoryExists($this->dir.'/Actions');
        config()->set('rsc.dir', $this->dir);
        config()->set('rsc.actions_dir', $this->dir.'/Actions');
    });

    afterEach(function () {
        File::deleteDirectory($this->dir);
    });

    function writeAction(string $dir, string $class, string $body): void
    {
        $namespace = 'RscDeclaredManifest'.uniqid();
        File::put("{$dir}/Actions/{$class}.php", "<?php\nnamespace {$namespace};\nuse Illuminate\\Routing\\Attributes\\Controllers\\Middleware;\nuse RscKit\\PublicAction;\n{$body}\n");
        require_once "{$dir}/Actions/{$class}.php";
    }

    it('writes each action\'s standing', function () {
        writeAction($this->dir, 'Billing', "#[Middleware('auth')]\nclass Billing { public function pay(int \$id): void {} }");
        writeAction($this->dir, 'Signup', 'class Signup { #[PublicAction] public function store(): void {} }');

        expect(Artisan::call('rsc:host-manifest', ['--print' => true]))->toBe(0)
            ->and(json_decode(Artisan::output(), true)['standings'])->toBe(['Billing.pay' => 'guarded', 'Signup.store' => 'public']);
    });

    it('fails on an action that says neither', function () {
        writeAction($this->dir, 'Loose', 'class Loose { public function go(): void {} }');

        $this->artisan('rsc:host-manifest', ['--print' => true])->assertFailed();
    });

    it('writes an empty object when there are no actions', function () {
        Artisan::call('rsc:host-manifest', ['--print' => true]);

        expect(Artisan::output())->toContain('"standings": {}');
    });

    it('and rsc:cache refuse the same action', function () {
        writeAction($this->dir, 'Open', 'class Open { public function go(): void {} }');

        $this->artisan('rsc:cache')->assertFailed();

        File::delete(RscKitServiceProvider::callablesCachePath());
    });
});
