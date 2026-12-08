<?php

namespace App\Events;

use App\Enums\SignUpMethod;
use App\Models\User;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * A brand-new account exists, whichever way it was made. A returning user
 * signing in again is not a new account and raises nothing.
 */
class AccountCreated implements ShouldDispatchAfterCommit
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public User $user,
        public SignUpMethod $method,
    ) {}
}
