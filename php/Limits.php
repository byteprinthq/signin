<?php

declare(strict_types=1);

namespace Signin;

use Illuminate\Support\Facades\RateLimiter;

final class Limits
{
    /** Counts first and looks then, so that many at the same moment do not all slip through. */
    public static function take(string $key, int $times, int $seconds): void
    {
        if (RateLimiter::hit($key, $seconds) > $times) {
            throw new Problem('too_many', [], 429);
        }
    }
}
