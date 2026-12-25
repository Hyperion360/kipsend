<?php // app/src/Mail/Dmarc/ReportArchive.php
namespace App\Mail\Dmarc;
use App\Mail\Bounce\Mime;

/**
 * Finds the report attached to a mail and returns its XML, unpacked from gzip or
 * zip if needed. Anyone can send this mail, so nothing is unpacked past MAX_BYTES
 * and bad input yields null, never an exception.
 */
final class ReportArchive
{
    public const MAX_BYTES = 10_000_000;

    private const TYPES = ['application/gzip', 'application/x-gzip', 'application/zip', 'application/x-zip-compressed', 'text/xml', 'application/xml'];

    public static function xml(string $raw): ?string
    {
        foreach (Mime::leaves(Mime::parse($raw)) as $leaf) {
            if (!self::looksLikeReport($leaf)) continue;
            $bytes = $leaf['body'];
            if (str_starts_with($bytes, "\x1f\x8b")) return self::gunzip($bytes);
            if (str_starts_with($bytes, "PK\x03\x04")) return self::unzip($bytes);
            return strlen($bytes) <= self::MAX_BYTES ? $bytes : null;
        }
        return null;
    }

    /** @param array{type:string, params:array<string,string>, headers:array<string,list<string>>, body:string} $leaf */
    private static function looksLikeReport(array $leaf): bool
    {
        if (in_array($leaf['type'], self::TYPES, true)) return true;
        $name = Mime::contentType(Mime::first($leaf['headers'], 'content-disposition'))['params']['filename'] ?? $leaf['params']['name'] ?? '';
        return preg_match('/\.(xml|xml\.gz|zip)\z/i', $name) === 1;
    }

    /** Inflates in small steps so a compression bomb is dropped soon after it passes the cap. */
    private static function gunzip(string $bytes): ?string
    {
        $ctx = inflate_init(ZLIB_ENCODING_GZIP);
        $out = '';
        for ($at = 0, $len = strlen($bytes); $at < $len && inflate_get_status($ctx) !== ZLIB_STREAM_END; $at += 1024) {
            $piece = @inflate_add($ctx, substr($bytes, $at, 1024));
            if ($piece === false) return null;
            $out .= $piece;
            if (strlen($out) > self::MAX_BYTES) return null;
        }
        return inflate_get_status($ctx) === ZLIB_STREAM_END ? $out : null;
    }

    /** A zip with exactly one entry. The entry is read from the archive, never extracted to a path it names. */
    private static function unzip(string $bytes): ?string
    {
        $file = tempnam(sys_get_temp_dir(), 'dmarc');
        if ($file === false) return null;
        $zip = new \ZipArchive();
        $open = false;
        try {
            chmod($file, 0600);
            if (file_put_contents($file, $bytes) !== strlen($bytes)) return null;
            $open = $zip->open($file) === true;
            if (!$open || $zip->numFiles !== 1) return null;
            $stat = $zip->statIndex(0);
            if ($stat === false || $stat['size'] > self::MAX_BYTES) return null;
            $stream = @$zip->getStreamIndex(0);
            if ($stream === false) return null;
            $out = '';
            // The declared size is the sender's claim, so the read is capped as well.
            while (strlen($out) <= self::MAX_BYTES) {
                $piece = @fread($stream, 65536);
                if ($piece === false || $piece === '') break;
                $out .= $piece;
            }
            fclose($stream);
            return strlen($out) === $stat['size'] ? $out : null;
        } finally {
            if ($open) $zip->close();
            unlink($file);
        }
    }
}
