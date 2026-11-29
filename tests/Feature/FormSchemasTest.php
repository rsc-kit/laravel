<?php

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Artisan;
use RscKit\CallableRegistry;
use RscKit\Rsc;
use RscKit\Support\FormSchemas;

class SignupRequest extends FormRequest
{
    public function schema(): Type
    {
        return JsonSchema::object(fn (JsonSchemaTypeFactory $s) => [
            'first_name' => $s->string()->min(2)->max(50)->required(),
            'email' => $s->string()->format('email')->max(255)->required(),
            'phone' => $s->string()->pattern('^\+?[0-9 ]{7,15}$'),
            'employees' => $s->integer()->min(1)->max(100000)->required(),
            'plan' => $s->string()->enum(['free', 'pro'])->required(),
            'start_date' => $s->string()->format('date'),
            'tags' => $s->array()->items($s->string()->max(20))->max(2),
            'address' => $s->object(fn (JsonSchemaTypeFactory $s) => [
                'city' => $s->string()->min(2)->required(),
            ]),
        ]);
    }

    public function rules(): array
    {
        return Rsc::rules($this->schema(), ['email' => 'not_in:taken@example.com']);
    }

    public function messages(): array
    {
        return ['plan.in' => 'Pick a plan we sell.'];
    }

    public function attributes(): array
    {
        return ['employees' => 'team size'];
    }
}

class RulesOnlyRequest extends FormRequest
{
    public function rules(): array
    {
        return ['name' => ['required']];
    }
}

class Signups
{
    public function store(SignupRequest $request): string
    {
        return 'ok';
    }

    public function plain(RulesOnlyRequest $request): string
    {
        return 'ok';
    }

    public function noForm(string $name): string
    {
        return $name;
    }
}

function signupSchema(): array
{
    return FormSchemas::for(SignupRequest::class);
}

it('writes a form request\'s schema and Laravel\'s messages for it', function () {
    ['schema' => $schema, 'messages' => $messages] = signupSchema();

    expect($schema['type'])->toBe('object')
        ->and($schema['required'])->toBe(['first_name', 'email', 'employees', 'plan'])
        ->and((array) $messages->first_name)->toBe([
            'required' => 'The first name field is required.',
            'type' => 'The first name field must be a string.',
            'minLength' => 'The first name field must be at least 2 characters.',
            'maxLength' => 'The first name field must not be greater than 50 characters.',
        ])
        ->and($messages->employees->minimum)->toBe('The team size field must be at least 1.')
        ->and($messages->plan->enum)->toBe('Pick a plan we sell.')
        ->and($messages->start_date->format)->toBe('The start date field must match the format Y-m-d.')
        ->and($messages->tags->maxItems)->toBe('The tags field must not have more than 2 items.')
        ->and($messages->{'address.city'}->required)->toBe('The address.city field is required.');
});

it('says what a submit would, for every field and keyword that fails', function () {
    $request = new SignupRequest;
    ['messages' => $messages] = signupSchema();

    $inputs = [
        ['first_name' => 'A', 'email' => 'nope', 'employees' => 0, 'plan' => 'gold', 'phone' => '12', 'start_date' => '2026-02-30'],
        ['first_name' => str_repeat('a', 51), 'employees' => 100001, 'tags' => ['a', 'b', 'c'], 'address' => ['city' => 'X']],
        ['first_name' => 5, 'employees' => 'many', 'tags' => [str_repeat('t', 21)]],
        [],
    ];

    $checked = 0;

    foreach ($inputs as $input) {
        $errors = validator($input, JsonSchema::rules($request->schema()), $request->messages(), $request->attributes())->errors()->toArray();

        foreach ($errors as $field => [$first]) {
            $key = preg_replace('/\.\d+(?=\.|$)/', '.*', $field);
            $known = array_values((array) ($messages->{$key} ?? []));

            // A list item is named by its index only once there is one: the
            // browser's message says "tags.*" where a submit says "tags.0".
            expect($known)->toContain(preg_replace('/(?<=\w)\.\d+(?=\.|\s)/', '.*', $first));
            $checked++;
        }
    }

    expect($checked)->toBeGreaterThan(12);
});

it('lists only the functions whose form request has a schema', function () {
    $schemas = FormSchemas::describe([
        'Signups.store' => [Signups::class, 'store'],
        'Signups.plain' => [Signups::class, 'plain'],
        'Signups.noForm' => [Signups::class, 'noForm'],
        'Signups.closure' => fn (SignupRequest $request) => 'ok',
    ]);

    expect(array_keys($schemas))->toBe(['Signups.closure', 'Signups.store']);
});

it('puts the schemas in rsc-host.json, as an object even with none', function () {
    app(CallableRegistry::class)->register('Signups.store', [Signups::class, 'store']);

    Artisan::call('rsc:host-manifest', ['--print' => true]);
    $manifest = json_decode(Artisan::output());

    expect($manifest->schemas->{'Signups.store'}->messages->email->format)
        ->toBe('The email field must be a valid email address.');

    expect(json_encode(['schemas' => (object) FormSchemas::describe([])]))->toBe('{"schemas":{}}');
});

it('adds rules of your own to the schema\'s rather than replacing them', function () {
    $rules = (new SignupRequest)->rules();

    expect($rules['email'])->toBe(['required', 'string', 'max:255', 'email', 'not_in:taken@example.com'])
        ->and(Rsc::rules(JsonSchema::object(fn ($s) => []), ['extra' => ['required']]))->toBe(['extra' => ['required']]);
});

it('refuses a schema that is not an object', function () {
    $request = new class extends FormRequest
    {
        public function schema(): array
        {
            return ['type' => 'string'];
        }
    };

    FormSchemas::for($request::class);
})->throws(RuntimeException::class, 'must describe an object');
