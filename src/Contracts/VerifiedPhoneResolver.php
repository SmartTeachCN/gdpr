<?php

namespace Flarum\Gdpr\Contracts;

use Flarum\User\User;

/** A server-side identity lookup, independent of SMS delivery. */
interface VerifiedPhoneResolver
{
    /**
     * Return the verified number, or null if the identity has no phone.
     *
     * @throws \Flarum\Foundation\ValidationException If the identity or phone cannot be verified.
     */
    public function forUser(User $user): ?string;
}
