<?php

namespace App\Vito\Plugins\Francescomalatesta\OvhDnsPlugin\Support;

use Illuminate\Http\Client\Response;
use RuntimeException;
use Throwable;

final class OvhApiException extends RuntimeException
{
    public function __construct(string $message, public readonly int $status = 0, ?Throwable $previous = null)
    {
        parent::__construct($message, $status, $previous);
    }

    public static function fromResponse(Response $response): self
    {
        $message = $response->json('message');

        if (! is_string($message) || $message === '') {
            $message = trim($response->body()) ?: $response->reason();
        }

        return new self("OVH API error ({$response->status()}): {$message}", $response->status());
    }
}
