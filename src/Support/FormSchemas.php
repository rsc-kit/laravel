<?php

namespace RscKit\Support;

use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Validator as Validators;
use Illuminate\Validation\Validator;
use RscKit\CallableRegistry;
use RuntimeException;
use Stringable;
use Throwable;

/**
 * A form request's schema(), for the browser to check a form with before it
 * is sent - rsc-host.json's "schemas":
 *
 *     { "Signup.store": { "schema": { ... }, "messages": { "email": { "required": "The email field is required." } } } }
 *
 * The messages are Laravel's, rendered here in the default locale with the
 * request's own messages() and attributes(): each JSON Schema keyword is the
 * one rule JsonSchema::rules() makes of it, so the browser says what a submit
 * would. A form request with only rules() sends nothing.
 */
class FormSchemas
{
    /** The rule each keyword becomes in JsonSchema::rules(), for its message. */
    private const KEYWORDS = [
        'minLength' => 'Min', 'maxLength' => 'Max',
        'minimum' => 'Min', 'maximum' => 'Max',
        'minItems' => 'Min', 'maxItems' => 'Max',
        'exclusiveMinimum' => 'Gt', 'exclusiveMaximum' => 'Lt',
        'multipleOf' => 'MultipleOf',
    ];

    private const TYPES = [
        'string' => 'String', 'integer' => 'Integer', 'number' => 'Numeric',
        'boolean' => 'Boolean', 'array' => 'List', 'object' => 'Array',
    ];

    /** @var array<string, array{0: string, 1: list<string>}> */
    private const FORMATS = [
        'email' => ['Email', []], 'uri' => ['Url', []], 'url' => ['Url', []],
        'uuid' => ['Uuid', []], 'date' => ['DateFormat', ['Y-m-d']], 'date-time' => ['Date', []],
    ];

    /**
     * @param  array<string, array{class-string, string}|class-string|Closure>  $callables
     * @return array<string, array{schema: array<string, mixed>, messages: object}>
     *
     * @throws RuntimeException when a schema() cannot be read, or Laravel is too old to check one
     */
    public static function describe(array $callables): array
    {
        $schemas = [];

        foreach ($callables as $name => $callable) {
            $class = CallableRegistry::formRequestOf($callable);

            if ($class === null || ! method_exists($class, 'schema')) {
                continue;
            }

            $schemas[$name] = self::for($class);
        }

        ksort($schemas);

        return $schemas;
    }

    /**
     * @param  class-string<FormRequest>  $class
     * @return array{schema: array<string, mixed>, messages: object}
     */
    public static function for(string $class): array
    {
        if (! method_exists(JsonSchema::class, 'rules')) {
            throw new RuntimeException("{$class}::schema() needs Laravel 13.43 or later, which turns a schema into rules with JsonSchema::rules().");
        }

        try {
            $request = app()->build($class);
            $schema = $request->schema();
            $schema = $schema instanceof Type ? $schema->toArray() : $schema;
        } catch (Throwable $e) {
            throw new RuntimeException("{$class}::schema() could not be read: {$e->getMessage()}", previous: $e);
        }

        if (! is_array($schema) || ($schema['type'] ?? null) !== 'object') {
            throw new RuntimeException("{$class}::schema() must describe an object - JsonSchema::object(fn (\$schema) => [...]).");
        }

        $render = self::renderer(JsonSchema::rules($schema), $request->messages(), $request->attributes());

        $messages = [];
        self::walk($schema, null, $render, $messages);

        return ['schema' => $schema, 'messages' => (object) array_map(fn (array $m) => (object) $m, $messages)];
    }

    /**
     * Laravel's message for a rule on a field, as the validator writes it.
     *
     * @param  array<string, array<int, mixed>>  $rules
     * @return Closure(string, string, list<string>): string
     */
    private static function renderer(array $rules, array $messages, array $attributes): Closure
    {
        $validator = Validators::make([], [], $messages, $attributes);

        return Closure::bind(function (string $attribute, string $rule, array $parameters) use ($rules) {
            // Unexploded: with no data, a wildcard rule would expand to
            // nothing, and its size messages would lose their type.
            // Strings only: a rule object is not a type, and the parser
            // reads the type from what is left.
            $this->rules = array_map(fn (array $list) => array_values(array_map('strval', array_filter(
                $list, fn ($rule) => is_string($rule) || $rule instanceof Stringable,
            ))), $rules);

            return $this->makeReplacements($this->getMessage($attribute, $rule), $attribute, $rule, $parameters);
        }, $validator, Validator::class);
    }

    /**
     * @param  array<string, mixed>  $schema
     * @param  array<string, array<string, string>>  $out
     */
    private static function walk(array $schema, ?string $path, Closure $render, array &$out): void
    {
        foreach ($schema['properties'] ?? [] as $name => $property) {
            $field = $path === null ? (string) $name : "{$path}.{$name}";

            if (in_array((string) $name, array_map('strval', $schema['required'] ?? []), true)) {
                $out[$field]['required'] = $render($field, 'Required', []);
            }

            self::field($property, $field, $render, $out);
        }
    }

    /**
     * @param  array<string, mixed>  $schema
     * @param  array<string, array<string, string>>  $out
     */
    private static function field(array $schema, string $field, Closure $render, array &$out): void
    {
        $types = array_values(array_diff((array) ($schema['type'] ?? []), ['null']));

        // A union is checked by its branches, which have no one message.
        if (count($types) === 1 && isset(self::TYPES[$types[0]])) {
            $out[$field]['type'] = $render($field, self::TYPES[$types[0]], []);
        }

        foreach (self::KEYWORDS as $keyword => $rule) {
            if (isset($schema[$keyword]) && is_numeric($schema[$keyword])) {
                $out[$field][$keyword] = $render($field, $rule, [(string) $schema[$keyword]]);
            }
        }

        if (isset($schema['pattern'])) {
            $out[$field]['pattern'] = $render($field, 'Regex', []);
        }

        if (isset($schema['format'], self::FORMATS[$schema['format']])) {
            [$rule, $parameters] = self::FORMATS[$schema['format']];
            $out[$field]['format'] = $render($field, $rule, $parameters);
        }

        if (isset($schema['enum']) && is_array($schema['enum'])) {
            $out[$field]['enum'] = $render($field, 'In', array_map(fn ($v) => is_scalar($v) ? (string) $v : json_encode($v), $schema['enum']));
        }

        if (($schema['uniqueItems'] ?? false) === true) {
            $out[$field]['uniqueItems'] = $render($field, 'Distinct', []);
        }

        if (($types[0] ?? null) === 'object') {
            self::walk($schema, $field, $render, $out);
        }

        if (($types[0] ?? null) === 'array' && is_array($schema['items'] ?? null)) {
            self::field($schema['items'], "{$field}.*", $render, $out);
        }
    }
}
