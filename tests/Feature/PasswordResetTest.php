<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

// Forgot password, reset with the emailed link, and change password while signed in
class PasswordResetTest extends TestCase
{
    private const NEUTRAL = 'If an account exists for this email, we have sent a link to reset the password. Check your inbox and spam folder.';

    /**
     * The emails "sent" so far (tests use the array mailer: nothing leaves the computer).
     *
     * @return array<int, Email>
     */
    private function sentEmails(): array
    {
        return collect(app('mailer')->getSymfonyTransport()->messages())
            ->map(fn ($sent) => $sent->getOriginalMessage())
            ->all();
    }

    private function forgot(string $email, string $ip = '10.0.0.1')
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->postJson('/api/v1/auth/forgot-password', ['email' => $email]);
    }

    // The token from the link inside the last email
    private function tokenFromLastEmail(): string
    {
        $emails = $this->sentEmails();
        $this->assertNotEmpty($emails, 'No email was sent.');
        preg_match('/reset-password\?token=([A-Za-z0-9]+)/', end($emails)->getHtmlBody(), $match);

        return $match[1];
    }

    private function reset(User $user, string $token, string $password = 'NewPass123')
    {
        return $this->postJson('/api/v1/auth/reset-password', [
            'token' => $token,
            'email' => $user->email,
            'password' => $password,
            'password_confirmation' => $password,
        ]);
    }

    public function test_forgot_password_gives_the_same_answer_for_every_email(): void
    {
        // The shop address comes from config (FRONTEND_URL), so the test sets its own value
        // and does not depend on anyone's .env
        config(['shop.frontend_url' => 'http://shop.test']);

        $customer = $this->makeCustomer(['email' => 'dara@test.com']);
        $staff = $this->makeStaff('order_staff');
        $disabled = $this->makeCustomer(['email' => 'off@test.com', 'is_active' => false]);

        // A customer, an unknown email, a staff member and a disabled account: the same answer
        foreach (['dara@test.com', 'nobody@test.com', $staff->email, $disabled->email] as $i => $email) {
            $this->forgot($email, "10.0.1.{$i}")->assertOk()->assertExactJson(['message' => self::NEUTRAL]);
        }

        // ...but only the active customer received an email
        $emails = $this->sentEmails();
        $this->assertCount(1, $emails);
        $this->assertSame('dara@test.com', $emails[0]->getTo()[0]->getAddress());
        $this->assertStringContainsString('http://shop.test/reset-password?token=', $emails[0]->getHtmlBody());
        $this->assertDatabaseHas('password_reset_tokens', ['email' => $customer->email]);
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $staff->email]);
    }

    public function test_the_answer_follows_the_language_of_the_shop(): void
    {
        $this->withHeader('Accept-Language', 'km')
            ->postJson('/api/v1/auth/forgot-password', ['email' => 'nobody@test.com'])
            ->assertOk()
            ->assertJsonPath('message', __('shop.password.link_sent', [], 'km'));
    }

    public function test_the_email_is_written_in_the_customers_language(): void
    {
        $this->makeCustomer(['email' => 'en@test.com', 'language' => 'en']);
        $this->makeCustomer(['email' => 'km@test.com', 'language' => 'km']);

        $this->forgot('en@test.com', '10.0.2.1');
        $this->forgot('km@test.com', '10.0.2.2');

        [$english, $khmer] = $this->sentEmails();
        $this->assertSame('Reset your Scott Shop password', $english->getSubject());
        $this->assertSame('កំណត់ពាក្យសម្ងាត់ Scott Shop របស់អ្នកឡើងវិញ', $khmer->getSubject());
        $this->assertStringContainsString('ផុតកំណត់ក្នុងរយៈពេល 60 នាទី', $khmer->getHtmlBody());

        // The API's own language did not change for the next request
        $this->assertSame('en', app()->getLocale());
    }

    public function test_a_reset_sets_the_password_works_once_and_logs_out_every_device(): void
    {
        $customer = $this->makeCustomer(['email' => 'dara@test.com']);
        $customer->createToken('phone');
        $customer->createToken('laptop');

        $this->forgot('dara@test.com');
        $token = $this->tokenFromLastEmail();

        // The new password follows the register rule (a letter and a number)
        $this->reset($customer, $token, 'onlyletters')->assertUnprocessable()->assertJsonValidationErrors('password');

        $this->reset($customer, $token)->assertOk()->assertJsonPath('message', 'Your password has been changed. Please sign in with your new password.');

        $this->assertTrue(Hash::check('NewPass123', $customer->fresh()->password));
        $this->assertSame(0, $customer->tokens()->count());

        // The same link a second time: refused
        $this->reset($customer, $token, 'Another123')->assertUnprocessable()->assertJsonValidationErrors('token');
        $this->assertTrue(Hash::check('NewPass123', $customer->fresh()->password));

        // The customer can sign in with the new password
        $this->postJson('/api/v1/auth/login', ['email' => 'dara@test.com', 'password' => 'NewPass123'])->assertOk();
    }

    public function test_a_reset_link_expires_after_60_minutes(): void
    {
        $customer = $this->makeCustomer(['email' => 'dara@test.com']);
        $this->forgot('dara@test.com');
        $token = $this->tokenFromLastEmail();

        $this->travel(61)->minutes();

        $this->reset($customer, $token)->assertUnprocessable()->assertJsonValidationErrors('token');
        $this->assertFalse(Hash::check('NewPass123', $customer->fresh()->password));
    }

    public function test_a_wrong_token_is_refused(): void
    {
        $customer = $this->makeCustomer();

        $this->reset($customer, str_repeat('a', 64))->assertUnprocessable()->assertJsonValidationErrors('token');
    }

    public function test_staff_and_disabled_accounts_cannot_use_a_public_reset(): void
    {
        $staff = $this->makeStaff('super_admin');
        $disabled = $this->makeCustomer(['is_active' => false]);

        // Even with a real token (made here directly, the forgot route never makes one for them)
        foreach ([$staff, $disabled] as $user) {
            $token = Password::broker()->createToken($user);

            $this->reset($user, $token)->assertUnprocessable()->assertJsonValidationErrors('token');
            $this->assertFalse(Hash::check('NewPass123', $user->fresh()->password));
        }
    }

    public function test_forgot_password_is_limited_per_ip_and_per_email(): void
    {
        // Per IP: 5 a minute, whatever the email
        for ($i = 1; $i <= 5; $i++) {
            $this->forgot("person{$i}@test.com", '10.0.3.1')->assertOk();
        }
        $this->forgot('person6@test.com', '10.0.3.1')->assertTooManyRequests();

        // Per email: 5 an hour, even from different IP addresses
        for ($i = 1; $i <= 5; $i++) {
            $this->forgot('target@test.com', "10.0.4.{$i}")->assertOk();
        }
        $this->forgot('TARGET@test.com', '10.0.4.99')->assertTooManyRequests();
    }

    public function test_a_second_request_within_a_minute_sends_no_second_email(): void
    {
        $this->makeCustomer(['email' => 'dara@test.com']);

        $this->forgot('dara@test.com', '10.0.5.1')->assertOk();
        $this->forgot('dara@test.com', '10.0.5.2')->assertOk()->assertJsonPath('message', self::NEUTRAL);

        $this->assertCount(1, $this->sentEmails());
    }

    public function test_change_password_keeps_this_device_and_logs_out_the_others(): void
    {
        $customer = $this->makeCustomer(['password' => 'OldPass123']);
        $thisDevice = $customer->createToken('this')->plainTextToken;
        $customer->createToken('other phone');

        $this->withToken($thisDevice)->patchJson('/api/v1/auth/password', [
            'current_password' => 'OldPass123',
            'password' => 'NewPass123',
            'password_confirmation' => 'NewPass123',
        ])->assertOk()->assertJsonPath('message', 'Your password has been changed. Other devices have been signed out.');

        $this->assertTrue(Hash::check('NewPass123', $customer->fresh()->password));
        $this->assertSame(['this'], $customer->tokens()->pluck('name')->all());
    }

    public function test_change_password_checks_the_current_password_and_the_new_one(): void
    {
        $customer = $this->makeCustomer(['password' => 'OldPass123']);
        $token = $customer->createToken('this')->plainTextToken;
        $change = fn (array $data) => $this->withToken($token)->patchJson('/api/v1/auth/password', $data);

        $change(['current_password' => 'Wrong123', 'password' => 'NewPass123', 'password_confirmation' => 'NewPass123'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.current_password.0', 'The current password is not correct.');

        $change(['current_password' => 'OldPass123', 'password' => 'OldPass123', 'password_confirmation' => 'OldPass123'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.password.0', 'The new password must be different from the current one.');

        $change(['current_password' => 'OldPass123', 'password' => '12345678', 'password_confirmation' => '12345678'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('password');

        $this->assertTrue(Hash::check('OldPass123', $customer->fresh()->password));
    }

    public function test_change_password_needs_a_signed_in_user(): void
    {
        $this->patchJson('/api/v1/auth/password', [])->assertUnauthorized();
    }
}
