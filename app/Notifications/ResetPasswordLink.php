<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The "reset your password" email. Only sent by email (never in the in-app list).
 *
 * The texts are in lang/{en,km}/shop.php (password.mail.*). Laravel writes the email in the
 * user's saved language, because User::preferredLocale() returns it.
 */
class ResetPasswordLink extends Notification
{
    public function __construct(private string $token) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        // The link opens the Angular reset page, which sends the token and email back to the API
        $url = config('shop.frontend_url').'/reset-password?'.http_build_query([
            'token' => $this->token,
            'email' => $notifiable->getEmailForPasswordReset(),
        ]);

        $minutes = (int) config('auth.passwords.users.expire');

        return (new MailMessage)
            ->subject(__('shop.password.mail.subject'))
            ->greeting(__('shop.password.mail.greeting', ['name' => $notifiable->name]))
            ->line(__('shop.password.mail.intro'))
            ->action(__('shop.password.mail.action'), $url)
            ->line(__('shop.password.mail.expire', ['minutes' => $minutes]))
            ->line(__('shop.password.mail.ignore'))
            ->salutation(__('shop.password.mail.salutation'));
    }
}
