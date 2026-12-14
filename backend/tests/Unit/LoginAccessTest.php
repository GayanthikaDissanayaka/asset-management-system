<?php

namespace Tests\Unit;

use App\Support\LoginAccess;
use Tests\TestCase;

class LoginAccessTest extends TestCase
{
    public function test_only_the_configured_email_is_allowed_to_sign_in(): void
    {
        config(['auth.allowed_login_email' => 'gayanthikamanmali2001@gmail.com']);

        $this->assertTrue(LoginAccess::allows('GayanthikaManmali2001@gmail.com'));
        $this->assertFalse(LoginAccess::allows('other@example.com'));
        $this->assertFalse(LoginAccess::allows(null));
    }

    public function test_an_empty_login_allowlist_denies_everyone(): void
    {
        config(['auth.allowed_login_email' => '']);

        $this->assertFalse(LoginAccess::allows('gayanthikamanmali2001@gmail.com'));
    }
}
