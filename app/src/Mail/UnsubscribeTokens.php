<?php // app/src/Mail/UnsubscribeTokens.php
namespace App\Mail;

/**
 * Signs and verifies the token inside an unsubscribe link: the message id plus a
 * truncated HMAC, so a link cannot be forged or guessed for another message.
 *
 * Two limits shape the encoding. The router only admits lowercase letters,
 * digits, - and _ in a path, so the token is lowercase base32. And the mailto
 * form puts the token in a local part capped at 64 characters, so the id is
 * packed as its 12 raw bytes: 12 + 16 bytes of MAC is 45 characters.
 */
final class UnsubscribeTokens
{
    private const MAC_BYTES = 16;
    private const ALPHABET = 'abcdefghijklmnopqrstuvwxyz234567';

    // Defaults let the container build an unready instance where nothing registered one.
    public function __construct(private ?string $secret = null, private string $baseUrl = 'http://localhost') {}

    public function ready(): bool
    {
        return $this->secret !== null && $this->secret !== '';
    }

    /** @throws ApiError when no secret is configured, so a link is never signed with nothing */
    public function sign(string $publicId): string
    {
        if (!$this->ready()) {
            throw new ApiError(500, 'unsubscribe_unavailable', 'Unsubscribe links need KIPSEND_SECRET to be set on the server.');
        }
        $raw = self::idBytes($publicId);
        if ($raw === null) throw new \InvalidArgumentException('Not a message id.');
        return self::b32($raw . $this->mac($raw));
    }

    /** The message public_id the token was signed for, or null for anything else. */
    public function verify(string $token): ?string
    {
        if (!$this->ready() || strlen($token) !== 45 || strspn($token, self::ALPHABET) !== 45) return null;
        $bytes = self::unb32($token);
        // The last character carries a spare bit; re-encoding refuses the second spelling it allows.
        if (self::b32($bytes) !== $token) return null;
        $raw = substr($bytes, 0, 12);
        // hash_equals keeps the comparison constant time.
        return hash_equals($this->mac($raw), substr($bytes, 12)) ? MessageId::fromBytes($raw) : null;
    }

    /**
     * The router reads /u/{x} as controller u, action x, so the public
     * /u/{token} is mapped to the action /u/go/{token} before routing.
     * Only a well-formed token is rewritten; any other path is left alone.
     */
    public static function routeUri(string $uri): string
    {
        return preg_replace('#^/u/([a-z2-7]{45})(?=\?|$)#D', '/u/go/$1', $uri) ?? $uri;
    }

    public function url(string $token): string
    {
        return rtrim($this->baseUrl, '/') . '/u/' . $token;
    }

    private function mac(string $raw): string
    {
        return substr(hash_hmac('sha256', $raw, (string) $this->secret, true), 0, self::MAC_BYTES);
    }

    private static function idBytes(string $publicId): ?string
    {
        return preg_match('/^' . MessageId::PATTERN . '$/D', $publicId) === 1 ? hex2bin(substr($publicId, 4)) : null;
    }

    private static function b32(string $bytes): string
    {
        $bits = '';
        foreach (str_split($bytes) as $c) $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
        $out = '';
        foreach (str_split($bits, 5) as $chunk) $out .= self::ALPHABET[bindec(str_pad($chunk, 5, '0'))];
        return $out;
    }

    private static function unb32(string $s): string
    {
        $bits = '';
        foreach (str_split($s) as $c) $bits .= str_pad(decbin((int) strpos(self::ALPHABET, $c)), 5, '0', STR_PAD_LEFT);
        $out = '';
        foreach (str_split(substr($bits, 0, intdiv(strlen($bits), 8) * 8), 8) as $byte) $out .= chr(bindec($byte));
        return $out;
    }
}
