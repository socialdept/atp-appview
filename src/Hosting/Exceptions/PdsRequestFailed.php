<?php

namespace SocialDept\AtpAppview\Hosting\Exceptions;

use Illuminate\Http\Client\Response;

class PdsRequestFailed extends HostException
{
    public function __construct(
        string $message,
        public readonly string $method,
        public readonly ?int $status = null,
        public readonly ?string $error = null,
    ) {
        parent::__construct($message);
    }

    public static function fromResponse(string $method, Response $response): self
    {
        $error = $response->json('error');
        $detail = $response->json('message') ?? $error ?? trim($response->body());

        return new self(
            "{$method} failed with {$response->status()}: {$detail}",
            $method,
            $response->status(),
            is_string($error) ? $error : null,
        );
    }
}
