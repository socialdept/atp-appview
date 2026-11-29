<?php

namespace SocialDept\AtpAppview\Hosting\Local;

use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use SocialDept\AtpAppview\Hosting\Exceptions\PdsRequestFailed;

/**
 * XRPC calls to the local PDS, signed in as its admin.
 */
class AdminClient
{
    public function __construct(
        private readonly Factory $http,
        private readonly string $url,
        private readonly Secrets $secrets,
        private readonly int $timeout = 10,
    ) {
    }

    /**
     * @param  array<string, string|list<string>>  $query  Lists repeat the parameter, as XRPC expects.
     * @return array<string, mixed>
     */
    public function get(string $method, array $query = []): array
    {
        $url = $this->endpoint($method);

        if ($query !== []) {
            $url .= '?'.self::query($query);
        }

        return $this->decode($method, $this->request()->get($url));
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    public function post(string $method, array $body = []): array
    {
        return $this->decode($method, $this->request()->asJson()->post($this->endpoint($method), $body));
    }

    public function url(): string
    {
        return $this->url;
    }

    /**
     * @param  array<string, string|list<string>>  $query
     */
    public static function query(array $query): string
    {
        $pairs = [];

        foreach ($query as $name => $value) {
            foreach ((array) $value as $one) {
                $pairs[] = rawurlencode((string) $name).'='.rawurlencode((string) $one);
            }
        }

        return implode('&', $pairs);
    }

    private function request(): PendingRequest
    {
        return $this->http
            ->withBasicAuth('admin', $this->secrets->adminPassword())
            ->acceptJson()
            ->timeout($this->timeout);
    }

    private function endpoint(string $method): string
    {
        return rtrim($this->url, '/').'/xrpc/'.$method;
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(string $method, Response $response): array
    {
        if ($response->failed()) {
            throw PdsRequestFailed::fromResponse($method, $response);
        }

        return (array) ($response->json() ?? []);
    }
}
