<?php // app/src/Mail/Attachments.php
namespace App\Mail;

/**
 * Checks and decodes the send request's 'attachments' list. Pure: no IO.
 * The limit on total size times recipients is SendService's, which knows the recipients.
 */
final class Attachments
{
    private const MAX_COUNT = 10;
    private const MAX_NAME_BYTES = 200;
    private const MAX_TYPE_BYTES = 127;
    /** Decoded bytes, all attachments of one request together. */
    private const MAX_BYTES = 5 * 1024 * 1024;
    /** Decoded bytes times recipients. */
    public const MAX_DELIVERED_BYTES = 10 * 1024 * 1024;

    /** @return list<array{filename:string,content_type:string,content:string}> content is the decoded bytes */
    public static function parse(mixed $in): array
    {
        if (!is_array($in) || !array_is_list($in)) self::refuse('invalid_attachments', "'attachments' must be a list.");
        if (count($in) > self::MAX_COUNT) self::refuse('too_many_attachments', 'At most ' . self::MAX_COUNT . ' attachments are allowed.');
        $out = [];
        $left = self::MAX_BYTES;
        foreach ($in as $item) {
            $name = is_array($item) ? ($item['filename'] ?? null) : null;
            $content = is_array($item) ? ($item['content'] ?? null) : null;
            $type = is_array($item) ? ($item['content_type'] ?? 'application/octet-stream') : null;
            if (!is_string($name) || !is_string($content) || !is_string($type)) {
                self::refuse('invalid_attachments', "Each attachment needs a 'filename' and a base64 'content' string; 'content_type' is an optional string.");
            }
            // The UTF-8 check comes first: a /u pattern fails, rather than matches, on bad bytes.
            // The \x{...} ranges are line separators and the direction overrides that can show "exe" as "pdf".
            if ($name === '' || strlen($name) > self::MAX_NAME_BYTES || preg_match('//u', $name) !== 1 || preg_match('/[\p{Cc}\x{2028}-\x{202E}\x{2066}-\x{2069}"\/\\\\]/u', $name) === 1) {
                self::refuse('invalid_attachment_filename', 'A filename is 1 to ' . self::MAX_NAME_BYTES . ' bytes of UTF-8 with no control characters, line separators, text direction overrides, quotes, slashes or backslashes.');
            }
            // \z, because $ would let a final newline through into the header.
            if (strlen($type) > self::MAX_TYPE_BYTES || preg_match('#\A[a-z0-9.+-]+/[a-z0-9.+-]+\z#', $type) !== 1) {
                self::refuse('invalid_attachment_type', "'content_type' must be a lowercase type/subtype such as application/pdf.");
            }
            // RFC 2046 forbids base64 on these two, and every part here is base64.
            if (str_starts_with($type, 'message/') || str_starts_with($type, 'multipart/')) {
                self::refuse('invalid_attachment_type', "'content_type' cannot be a message/* or multipart/* type.");
            }
            // Refused on length alone, so an oversized string is never decoded. Whitespace is
            // left out of the count because decoding skips it.
            $encoded = strlen($content);
            foreach ([' ', "\t", "\r", "\n"] as $space) $encoded -= substr_count($content, $space);
            if ($encoded > 4 * intdiv($left + 2, 3)) self::tooLarge();
            $bytes = base64_decode($content, true);
            if ($bytes === false) self::refuse('invalid_attachment_content', "An attachment's 'content' is not valid base64.");
            $left -= strlen($bytes);
            if ($left < 0) self::tooLarge();
            $out[] = ['filename' => $name, 'content_type' => $type, 'content' => $bytes];
        }
        return $out;
    }

    private static function tooLarge(): never
    {
        self::refuse('attachments_too_large', 'Attachments are limited to ' . (self::MAX_BYTES >> 20) . ' MB in total.');
    }

    private static function refuse(string $code, string $message): never
    {
        throw new ApiError(422, $code, $message);
    }
}
