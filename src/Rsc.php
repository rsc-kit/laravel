<?php

namespace RscKit;

use Illuminate\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Arr;

/**
 * The entry point an action reaches for.
 *
 *     Rsc::revalidate('orders');
 *
 * Says that whatever the action just changed makes that part of the page
 * stale. The answer to the action carries the re-rendered part back with it,
 * rather than the browser asking again once it has been told.
 *
 *     Rsc::changed("team:$teamId:repos");
 *
 * Says that data a page names by name changed - from anywhere, not only an
 * action - and every open tab showing it refreshes.
 *
 *     Rsc::refuse('Still in use', ['blockers' => $links]);
 *
 * Declines on purpose, with a message and data the page can act on.
 */
class Rsc
{
    /**
     * A schema's rules, with more of your own for what JSON Schema cannot say.
     *
     *     public function rules(): array
     *     {
     *         return Rsc::rules($this->schema(), ['email' => ['unique:users']]);
     *     }
     *
     * Added to the field's rules: writing a key after spreading
     * JsonSchema::rules() would replace them. The browser checks the schema;
     * the extras are the server's alone.
     *
     * @param  array<string, mixed>  $extras
     * @return array<string, array<int, mixed>>
     */
    public static function rules(Type|array $schema, array $extras = []): array
    {
        $rules = JsonSchema::rules($schema);

        foreach ($extras as $field => $more) {
            $rules[$field] = [...$rules[$field] ?? [], ...(is_string($more) ? explode('|', $more) : Arr::wrap($more))];
        }

        return $rules;
    }

    public static function revalidate(string ...$targets): void
    {
        app(Revalidation::class)->mark(...$targets);
    }

    /**
     * Say these names changed, so every open tab showing them refreshes.
     *
     *     Rsc::changed("team:$teamId:repos");   // from a webhook, a job, a listener
     *
     * Unlike revalidate(), not tied to an action's answer: a version moves
     * in the cache, and the renderer's watchers see it. See Versions.
     */
    public static function changed(string ...$names): void
    {
        app(Versions::class)->changed(...$names);
    }

    /**
     * Decline, with a message for the person asking and data the page can act on.
     *
     *     if ($project->orders()->exists()) {
     *         Rsc::refuse('Still in use', ['blockers' => $project->orders->map(fn ($o) => [
     *             'id' => $o->id, 'href' => route('orders.show', $o),
     *         ])]);
     *     }
     *
     * The message is shown as written - never replaced by a generic one - and
     * the data reaches the page as the action's `result.refusal`, once its
     * `.refusal(schema)` has checked it. 409 unless told otherwise.
     */
    public static function refuse(string $message, mixed $data = null, int $status = 409): never
    {
        throw new RscRefusalException($message, $data, $status);
    }

    /**
     * Whether this call is for a prefetch: a page the visitor has not opened
     * yet, fetched as its link came into view or was hovered.
     *
     *     if (! Rsc::prefetching()) {
     *         $request->user()->touchLastSeen();
     *     }
     *
     * The session needs no such check - a prefetch's is never saved - but a
     * write of your own, to the database or a cache, does. False outside a
     * host call, and believed only past the secret.
     */
    public static function prefetching(): bool
    {
        return app()->bound('request') && request()->attributes->get(Http\HostCallDispatcher::PREFETCH_ATTRIBUTE) === true;
    }

    /** Everything below the layouts, without re-rendering the layouts. */
    public const PAGE = 'page';
}
