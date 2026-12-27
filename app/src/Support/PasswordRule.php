<?php // app/src/Support/PasswordRule.php
namespace App\Support;

/** What a new password may not be: the reset page, the /admin row editor and bin/kip all ask here. */
final class PasswordRule
{
    /** A password is the only factor here, and NIST SP 800-63B asks 15 characters of one. */
    public const MIN = 15;
    /** The repeated-chunk check takes quadratic time and runs before a reset link is checked, so the input is bounded. */
    private const MAX = 1024;

    /** Rows of keys and letters that people type straight through. */
    private const RUNS = ['abcdefghijklmnopqrstuvwxyz', '1234567890qwertyuiopasdfghjklzxcvbnm', '0123456789'];

    /**
     * Why a new password is refused, or null. Length does most of the work. This turns away what a
     * guesser tries first: one chunk repeated, a few characters, or a straight run, also when padded
     * with the account's own name, "password" or "kipsend".
     */
    public static function problem(string $password, string $email): ?string
    {
        if (strlen($password) < self::MIN) {
            return 'Password must be at least ' . self::MIN . ' characters.';
        }
        if (strlen($password) > self::MAX) {
            return 'Password can be at most ' . self::MAX . ' characters.';
        }
        $email = strtolower($email);
        $name = (string) strstr($email, '@', true);
        $known = array_filter([$email, strlen($name) >= 3 ? $name : '', 'password', 'kipsend']);
        $rest = str_replace($known, '', strtolower($password)); // what is left has to carry it
        $guessable = count(count_chars($rest, 1)) < 5
            || str_contains(substr($rest . $rest, 1, -1), $rest); // one chunk, repeated
        foreach (self::RUNS as $run) {
            $long = str_repeat($run, intdiv(strlen($rest), strlen($run)) + 2);
            $guessable = $guessable || str_contains($long, $rest) || str_contains(strrev($long), $rest);
        }
        if ($guessable) {
            return 'That password is too easy to guess. Use a few unrelated words.';
        }
        // password_hash() throws on a NUL byte: a 500, not a form error.
        return str_contains($password, "\0") ? 'Password cannot contain a NUL byte.' : null;
    }
}
