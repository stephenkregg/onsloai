<?php

declare(strict_types=1);

namespace App\Auth;

/** Thrown by Gate::authorize(). The message is safe to show: it never says whether the record exists. */
final class AuthorizationException extends \RuntimeException
{
    public function __construct(string $message = 'You don\'t have permission to do that.')
    {
        parent::__construct($message);
    }
}
