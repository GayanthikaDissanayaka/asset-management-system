<?php

namespace App\Support;

final class LoginAccess
{
    public static function allows(?string $email): bool
    {
        $allowedEmail = mb_strtolower(trim((string) config('auth.allowed_login_email')));

        return $allowedEmail !== ''
            && $email !== null
            && mb_strtolower(trim($email)) === $allowedEmail;
    }
}
