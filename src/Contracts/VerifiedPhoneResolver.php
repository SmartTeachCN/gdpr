<?php

namespace Flarum\Gdpr\Contracts;

use Flarum\User\User;

/** Implemented by the site's phone binding extension, not the SMS transport. */
interface VerifiedPhoneResolver
{
    /** Return the current verified number, or null if no such binding exists. */
    public function forUser(User $user): ?string;
}
