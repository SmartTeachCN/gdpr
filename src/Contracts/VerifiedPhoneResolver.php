<?php

namespace Flarum\Gdpr\Contracts;

use Flarum\User\User;

/** Account closure notification only. Never use the result as proof of identity or phone ownership. */
interface VerifiedPhoneResolver
{
    /**
     * Return the recipient allowed by the site's notification policy, or null if no phone is bound.
     *
     * @throws \Flarum\Foundation\ValidationException If the identity or number fails the policy.
     */
    public function forUser(User $user): ?string;
}
