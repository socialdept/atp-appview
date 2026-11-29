# Writing hooks

A hook puts the app's own rule in front of chosen PDS methods: refuse a request before the PDS sees it, or change what the PDS answered. Hooks are built from the container, so their constructors can take any service.

```php
use Illuminate\Http\Request;
use SocialDept\AtpAppview\Hosting\Proxy\Hook;
use Symfony\Component\HttpFoundation\Response;

class RequireTermsAccepted extends Hook
{
    public function methods(): array
    {
        return ['com.atproto.server.createAccount', self::SIGN_UP_API];
    }

    public function before(Request $request): ?Response
    {
        if (TermsAcceptance::missingFor($this->body($request)['email'] ?? null)) {
            return $this->refuse($request, 'InvalidRequest', ['error' => 'invalid_request'], 'Accept the terms first.');
        }

        return null;
    }
}
```

Add it to `hosting.proxy.hooks`, in the place it should run, then print the web server's site again with `appview:host:caddy` or `appview:host:nginx` so the new paths go through the app:

```php
// config/atp-appview/hosting.php
'proxy' => [
    'hooks' => [
        SocialDept\AtpAppview\Hosting\Proxy\Hooks\ReservedHandles::class,
        App\Hooks\RequireTermsAccepted::class,
        // ...
    ],
],
```

## The parts

| Part | What it does |
|---|---|
| `methods()` | The XRPC methods it runs on, such as `com.atproto.server.createAccount`, or other PDS paths, such as `account/sign-up`. The web server only sends these through the app. |
| `before($request)` | Runs before the PDS. Return a response to answer in its place, or null to go on. No later hook's `before()` runs after one answers. |
| `after($request, $response)` | Runs after the PDS answered, in every matching hook. Return the response, changed or not. |

Helpers for both:

| Helper | What it does |
|---|---|
| `$this->body($request)` | The request's JSON body, or an empty array |
| `$this->error($error, $message, $status = 400)` | An XRPC error, as the PDS would send it |
| `$this->refuse($request, $xrpcError, $oauth, $message)` | A refusal in the caller's shape: XRPC's for `/xrpc` methods, OAuth's for the PDS's sign-up pages |
| `$this->replaceBody($response, $body)` | A new body for the PDS's answer, dropping the headers that described the old one |

`Hook::SIGN_UP_API` is the path the PDS's own sign-up pages post to, with the same handle, email, password and `inviteCode` as `createAccount`. List it next to `createAccount` to cover both.

> [!TIP]
> A hook only runs on requests that reach the public hostname through the web server. To act on record writes, listen for [`RecordWriting`](events.md#refusing-a-write) instead of writing a hook.
