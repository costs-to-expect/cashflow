<?php

declare(strict_types=1);

namespace App\Actions\Recurring;

use RuntimeException;

/**
 * Posting a recurring occurrence stopped part way. Everything done before
 * the failure is already saved, so running it again resumes. Never carries
 * anything but a short human-readable message: it can end up in a log, in
 * failed_jobs, or on the Recurring page.
 */
class PostFailed extends RuntimeException
{
    public function __construct(public readonly PostFailure $reason, string $message)
    {
        parent::__construct($message);
    }

    /**
     * @param  string  $doing  what was being attempted, e.g. "Adding the expense to a resource in the split"
     * @param  array<string, mixed>  $fields  the API's validation errors, if it sent any
     */
    public static function fromResponse(string $doing, int $status, array $fields = []): self
    {
        $reason = PostFailure::fromStatus($status);

        $message = match (true) {
            $reason !== PostFailure::Data => "{$doing} failed (HTTP {$status}).",
            $status === 404 => "{$doing} failed, something it refers to no longer exists.",
            $fields !== [] => "{$doing} was rejected: ".self::describe($fields),
            default => "{$doing} was rejected by the API (HTTP {$status}).",
        };

        return new self($reason, $message);
    }

    public static function unreachable(): self
    {
        return new self(PostFailure::Unavailable, 'The API could not be reached.');
    }

    /**
     * The API nests each field's messages under an "errors" key.
     *
     * @param  array<string, mixed>  $fields
     */
    private static function describe(array $fields): string
    {
        $messages = [];

        foreach ($fields as $field => $errors) {
            $errors = is_array($errors) ? ($errors['errors'] ?? $errors) : [$errors];

            foreach ((array) $errors as $error) {
                if (is_string($error)) {
                    $messages[] = "{$field}: {$error}";
                }
            }
        }

        return implode('; ', $messages);
    }
}
