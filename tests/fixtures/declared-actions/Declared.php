<?php

/*
 * Server actions for DeclaredActionsTest, one standing each. Loaded by path
 * and found by the actions directory the test points at this folder.
 */

namespace RscTestDeclared;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Authorize;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Illuminate\Routing\Attributes\Controllers\WithoutMiddleware;
use Illuminate\Support\Facades\Cache;
use RscKit\PublicAction;

enum Size: string
{
    case Small = 'small';
    case Large = 'large';
}

class Store extends FormRequest
{
    public function rules(): array
    {
        return ['name' => ['required', 'string']];
    }
}

class Mailer {}

#[Middleware('auth')]
class Orders
{
    public function create(Store $request): string
    {
        Cache::increment('declared.ran');

        return 'created';
    }

    public function cancel(int $id, ?string $reason, Size $size, Request $request, Mailer $mailer): string
    {
        return 'cancelled';
    }

    #[WithoutMiddleware('auth')]
    public function peek(): string
    {
        return 'peeked';
    }
}

class Newsletter
{
    #[PublicAction]
    public function join(): string
    {
        return 'joined';
    }

    // A public helper on an action class is an endpoint too, and says nothing.
    public function helper(): string
    {
        Cache::increment('declared.ran');

        return 'helped';
    }

    #[Authorize('admin')]
    public function export(): string
    {
        return 'exported';
    }
}

#[PublicAction]
class Contact
{
    public function send(): string
    {
        return 'sent';
    }
}

// The parent's #[PublicAction] is not the child's: public is said where the
// action is written.
class Subscribe extends Contact {}

class Both
{
    #[Middleware('auth')]
    #[PublicAction]
    public function save(): string
    {
        return 'saved';
    }
}

#[PublicAction]
class Unchecked
{
    public function untyped($value): void {}

    public function anything(mixed $value): void {}

    public function list(array $ids): void {}

    public function thing(object $value): void {}

    public function union(int|array $value): void {}

    public function scalars(int|string $value, float $amount, bool $on): void {}
}
