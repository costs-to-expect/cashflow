<?php

declare(strict_types=1);

namespace App\Actions\Recurring;

/**
 * Why posting a recurring occurrence stopped, which is what decides what
 * happens next (see PostFailed and the PostRecurringExpense job).
 */
enum PostFailure
{
    /** 401/403: the signed-in user's token is no longer valid, which says nothing about the template. */
    case TokenRejected;

    /** 429: the API's rate limit. Back off and try again. */
    case RateLimited;

    /** A 5xx or no connection: the API is having a bad time. Back off, then wait for the next trigger. */
    case Unavailable;

    /** Anything else the API refused (422, 404, ...): the template itself needs attention. */
    case Data;

    public static function fromStatus(int $status): self
    {
        return match (true) {
            $status === 401, $status === 403 => self::TokenRejected,
            $status === 429 => self::RateLimited,
            $status >= 500 => self::Unavailable,
            default => self::Data,
        };
    }
}
