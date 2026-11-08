<?php // app/src/Mail/ApiError.php
namespace App\Mail;

/** A send request the API refuses, with the HTTP status and a stable error code. */
final class ApiError extends \RuntimeException
{
    /** @param array<string,mixed> $details extra fields returned under error.details
     *  @param array<string,string> $headers extra response headers, such as Retry-After */
    public function __construct(public readonly int $status, public readonly string $errorCode, string $message, public readonly array $details = [], public readonly array $headers = [])
    {
        parent::__construct($message);
    }
}
