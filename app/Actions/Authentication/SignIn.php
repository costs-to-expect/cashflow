<?php

declare(strict_types=1);

namespace App\Actions\Authentication;

use App\Actions\ApiActionResult;
use App\Actions\Recurring\QueueDueRecurringExpenses;
use App\Auth\Guard\Api\Guard;
use Illuminate\Support\Facades\Auth;

class SignIn
{
    public function __construct(private readonly QueueDueRecurringExpenses $queueDueRecurringExpenses) {}

    public function __invoke(string $email, string $password, bool $remember = false): ApiActionResult
    {
        if (trim($email) === '' || trim($password) === '') {
            return ApiActionResult::validationFailed([
                'email' => ['Please enter your email address and password.'],
            ]);
        }

        /** @var Guard $guard */
        $guard = Auth::guard('web');

        if ($guard->attempt($email, $password, $remember)) {
            // Anything that fell due while they were away is posted in the
            // background, with the token they have just signed in with.
            ($this->queueDueRecurringExpenses)((string) $guard->signedInUserId(), (string) $guard->signedInBearer());

            return ApiActionResult::success();
        }

        return ApiActionResult::validationFailed($guard->errors());
    }
}
