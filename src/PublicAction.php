<?php

namespace RscKit;

use Attribute;

/**
 * A server action anyone may call, on purpose: a contact form, a newsletter
 * sign-up, signing in.
 *
 * Every action says who may call it - a guard (#[Middleware], #[Authorize]),
 * or this - because an action is a public endpoint whatever page shows its
 * button, and one nobody decided about is refused by rsc:host-manifest.
 *
 * Said where the action is written: on the method, or on the class for all of
 * its methods. A parent's does not reach a class that extends it, and a guard
 * beside it is an error - say which one you mean.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]
final class PublicAction {}
