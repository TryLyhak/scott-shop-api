<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Customer passwords: "forgot password" emails, resetting with the emailed token,
 * and changing the password while signed in.
 *
 * Laravel's password broker stores each token HASHED in password_reset_tokens,
 * refuses tokens older than 60 minutes (config/auth.php) and deletes a token once used.
 */
class PasswordService
{
    /**
     * Send a reset link, but only to an active customer account.
     *
     * The caller always answers with the same message, so nobody can find out from the
     * answer whether an email has an account (no "user enumeration"). Staff accounts are
     * reset by an admin instead (Admin > Staff), and disabled accounts get nothing.
     */
    public function sendResetLink(string $email): void
    {
        $user = User::where('email', $email)->first();

        if (! $user || ! $this->mayUseForgotPassword($user)) {
            return;
        }

        // The broker also refuses a second link for the same account within 60 seconds.
        // We ignore its answer on purpose: the customer always sees the same message.
        Password::broker()->sendResetLink(['email' => $user->email]);
    }

    /**
     * Set a new password with the emailed token. Afterwards every device is logged out.
     *
     * @param  array{token: string, email: string, password: string}  $data
     *
     * @throws ValidationException when the token is wrong, expired or already used
     */
    public function reset(array $data): void
    {
        $user = User::where('email', $data['email'])->first();

        // A staff or disabled account never gets a public reset (same answer as a bad token)
        if ($user && ! $this->mayUseForgotPassword($user)) {
            throw $this->invalidToken();
        }

        $status = Password::broker()->reset(
            ['email' => $data['email'], 'token' => $data['token'], 'password' => $data['password']],
            function (User $user, string $password) {
                $user->forceFill([
                    'password' => $password, // hashed by the model's "hashed" cast
                    'remember_token' => Str::random(60),
                ])->save();

                // Someone may know the old password: log out everywhere (the customer signs in again)
                $user->tokens()->delete();

                event(new PasswordReset($user));
            },
        );

        if ($status !== Password::PASSWORD_RESET) {
            throw $this->invalidToken();
        }
    }

    /**
     * Change the password while signed in. This device stays logged in, the others are logged out.
     */
    public function change(User $user, string $newPassword): void
    {
        $user->forceFill(['password' => $newPassword])->save();

        $this->logoutOtherDevices($user);
    }

    /**
     * Delete every token of this user except the one used for the current request.
     */
    public function logoutOtherDevices(User $user): void
    {
        // Tests sign in without a real token (TransientToken): then there is nothing to keep
        $current = $user->currentAccessToken();

        $user->tokens()
            ->when($current instanceof PersonalAccessToken, fn ($tokens) => $tokens->whereKeyNot($current->getKey()))
            ->delete();
    }

    // Only active customer accounts may use "forgot password"
    private function mayUseForgotPassword(User $user): bool
    {
        return $user->is_active && ! $user->isStaff();
    }

    private function invalidToken(): ValidationException
    {
        return ValidationException::withMessages(['token' => __('shop.password.invalid_token')]);
    }
}
