<?php

namespace App\Enums;

/**
 * How a new account was created on the website.
 */
enum SignUpMethod: string
{
    /** The registration form: name, email and password. */
    case Email = 'email';

    /** Signing in with Google for the first time. */
    case Google = 'google';

    public function label(): string
    {
        return match ($this) {
            self::Email => 'Email and password',
            self::Google => 'Google',
        };
    }
}
