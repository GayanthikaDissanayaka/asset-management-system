<?php

namespace App\Support;

class TemporaryPassword
{
    public static function generate(): string
    {
        $upper = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
        $lower = 'abcdefghijkmnopqrstuvwxyz';
        $digits = '23456789';
        $all = $upper . $lower . $digits;

        $characters = [
            $upper[random_int(0, strlen($upper) - 1)],
            $lower[random_int(0, strlen($lower) - 1)],
            $digits[random_int(0, strlen($digits) - 1)],
        ];

        while (count($characters) < 12) {
            $characters[] = $all[random_int(0, strlen($all) - 1)];
        }

        shuffle($characters);

        return implode('', $characters);
    }
}
