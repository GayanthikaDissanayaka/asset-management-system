<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\AuthController;
use Illuminate\Http\Request;
use Tests\TestCase;

class PasswordResetMailConfigurationTest extends TestCase
{
    public function test_log_mailer_does_not_report_a_reset_email_as_sent(): void
    {
        config(['mail.default' => 'log']);

        $request = Request::create('/api/auth/forgot-password', 'POST', [
            'email' => 'user@example.com',
        ]);
        $response = app(AuthController::class)->sendPasswordResetLink($request);

        $this->assertSame(503, $response->getStatusCode());
        $this->assertSame(
            'Password reset email delivery is not configured. Set MAIL_USERNAME and MAIL_PASSWORD for the backend.',
            $response->getData(true)['message']
        );
    }

    public function test_smtp_without_credentials_does_not_attempt_to_send(): void
    {
        config([
            'mail.default' => 'smtp',
            'mail.mailers.smtp.username' => null,
            'mail.mailers.smtp.password' => null,
        ]);

        $request = Request::create('/api/auth/forgot-password', 'POST', [
            'email' => 'user@example.com',
        ]);
        $response = app(AuthController::class)->sendPasswordResetLink($request);

        $this->assertSame(503, $response->getStatusCode());
        $this->assertSame(
            'Password reset email delivery is not configured. Set MAIL_USERNAME and MAIL_PASSWORD for the backend.',
            $response->getData(true)['message']
        );
    }
}
