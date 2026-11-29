<?php

namespace SocialDept\AtpAppview\Hosting\Proxy;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Runs on requests to the PDS that the web server sends through the
 * application. before() can answer in place of the PDS. after() can change
 * what the PDS answered.
 */
abstract class Hook
{
    /**
     * The sign-up behind the PDS's own sign-up pages: /account/sign-up, and an
     * OAuth sign-in started with prompt=create. It takes the same handle,
     * email, password and inviteCode as createAccount, and answers errors in
     * OAuth's shape.
     */
    public const SIGN_UP_API = '@atproto/oauth-provider/~api/sign-up';

    public const HANDLE_CHECK_API = '@atproto/oauth-provider/~api/verify-handle-availability';

    /**
     * The XRPC methods it runs on, such as com.atproto.server.createAccount,
     * or other PDS paths, such as account/sign-up. The web server only sends
     * these through the application, so appview:host:caddy reads them from here.
     *
     * @return list<string>
     */
    abstract public function methods(): array;

    public function before(Request $request): ?Response
    {
        return null;
    }

    public function after(Request $request, Response $response): Response
    {
        return $response;
    }

    /**
     * An XRPC error, as the PDS would send it.
     */
    protected function error(string $error, string $message, int $status = 400): JsonResponse
    {
        return new JsonResponse(['error' => $error, 'message' => $message], $status);
    }

    /**
     * A refusal in the shape the caller understands: XRPC's for /xrpc
     * methods, OAuth's for the PDS's sign-up pages.
     *
     * @param  array<string, string>  $oauth  error, and reason for handle_unavailable
     */
    protected function refuse(Request $request, string $xrpcError, array $oauth, string $message): JsonResponse
    {
        if (str_contains($request->path(), '/xrpc/')) {
            return $this->error($xrpcError, $message);
        }

        return new JsonResponse(['error' => $oauth['error'] ?? 'invalid_request', 'error_description' => $message] + array_diff_key($oauth, ['error' => true]), 400);
    }

    /**
     * Replaces the body of a proxied response, dropping the headers that described the old one.
     */
    protected function replaceBody(Response $response, string $body): Response
    {
        $response->setContent($body);
        $response->headers->set('Content-Length', (string) strlen($body));
        $response->headers->remove('ETag');
        $response->headers->remove('Last-Modified');
        $response->headers->remove('Content-Encoding');

        return $response;
    }

    /**
     * The JSON body of a request, or an empty array.
     *
     * @return array<string, mixed>
     */
    protected function body(Request $request): array
    {
        $decoded = json_decode($request->getContent(), true);

        return is_array($decoded) ? $decoded : [];
    }
}
