<?php

namespace SocialDept\AtpAppview\Hosting\Proxy;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * Takes the PDS requests the web server sends through the application,
 * runs their hooks, and forwards whatever the hooks do not answer to the
 * PDS. The web server rewrites /xrpc/<method> on the PDS hostname to
 * /<proxy.path>/xrpc/<method> here.
 */
class ProxyController
{
    /** Headers that describe one connection, never passed on. */
    private const HOP_BY_HOP = [
        'connection', 'keep-alive', 'proxy-authenticate', 'proxy-authorization', 'te', 'trailer',
        'transfer-encoding', 'upgrade', 'host', 'content-length',
    ];

    public function __construct(
        private readonly Hooks $hooks,
        private readonly Factory $http,
        private readonly string $upstream,
        private readonly string $hostname,
        private readonly int $timeout,
    ) {
    }

    public function __invoke(Request $request, string $path): SymfonyResponse
    {
        // A browser's preflight carries no body for the hooks to check. The PDS answers it with its CORS headers.
        if ($request->isMethod('OPTIONS')) {
            return $this->forward($request, $path);
        }

        $method = str_starts_with($path, 'xrpc/') ? substr($path, 5) : $path;
        $hooks = $this->hooks->for($method);

        foreach ($hooks as $hook) {
            if ($answer = $hook->before($request)) {
                return $this->readableByBrowsers($answer);
            }
        }

        $response = $this->forward($request, $path);

        foreach ($hooks as $hook) {
            $response = $hook->after($request, $response);
        }

        return $this->readableByBrowsers($response);
    }

    /**
     * The PDS lets any origin read its answers. A hook's own answer, such as a refused
     * sign-up, gets the same header, so a browser can show why.
     */
    private function readableByBrowsers(SymfonyResponse $response): SymfonyResponse
    {
        if (! $response->headers->has('Access-Control-Allow-Origin')) {
            $response->headers->set('Access-Control-Allow-Origin', '*');
        }

        return $response;
    }

    private function forward(Request $request, string $path): SymfonyResponse
    {
        $url = rtrim($this->upstream, '/').'/'.ltrim($path, '/');

        // The raw query: PHP's parsing keeps only the last of a repeated parameter, and XRPC repeats them.
        $query = (string) $request->server->get('QUERY_STRING', '');

        if ($query !== '') {
            $url .= '?'.$query;
        }

        $headers = [];

        foreach ($request->headers->all() as $name => $values) {
            if (in_array($name, self::HOP_BY_HOP, true) || str_starts_with($name, 'x-forwarded-') || in_array($name, ['accept-encoding', 'content-type'], true)) {
                continue;
            }

            $headers[$name] = $values;
        }

        $headers['host'] = $this->hostname;
        $headers['x-forwarded-for'] = (string) $request->ip();
        $headers['x-forwarded-proto'] = 'https';
        $headers['x-forwarded-host'] = $this->hostname;
        // Hooks read and rewrite bodies, so they come back uncompressed. The web server can compress them again.
        $headers['accept-encoding'] = 'identity';

        try {
            $upstream = $this->http
                ->withHeaders($headers)
                ->withOptions(['allow_redirects' => false, 'decode_content' => false, 'http_errors' => false])
                ->timeout($this->timeout)
                ->withBody($request->getContent(), (string) $request->headers->get('content-type', ''))
                ->send($request->getMethod(), $url);
        } catch (ConnectionException $e) {
            Log::warning('atp-appview could not reach the PDS.', ['url' => $url, 'error' => $e->getMessage()]);

            return new JsonResponse(['error' => 'UpstreamFailure', 'message' => 'The PDS did not answer.'], 502);
        }

        $response = new Response($upstream->body(), $upstream->status());

        foreach ($upstream->headers() as $name => $values) {
            if (in_array(strtolower($name), self::HOP_BY_HOP, true)) {
                continue;
            }

            $response->headers->set($name, $values);
        }

        return $response;
    }
}
