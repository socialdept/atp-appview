<?php

namespace SocialDept\AtpAppview\Auth;

use Closure;
use Illuminate\Routing\Router;
use SocialDept\AtpAppview\Features\Realtime as RealtimeFeature;
use SocialDept\AtpAppview\Http\Controllers\Auth\OAuthController;
use SocialDept\AtpAppview\Http\Controllers\Auth\PasswordController;
use SocialDept\AtpAppview\Http\Controllers\Auth\SessionController;
use SocialDept\AtpAppview\Http\Controllers\Auth\SignInViewController;
use SocialDept\AtpAppview\Xrpc\ServiceIdentity;

/**
 * Frontend-mode sign-in: the routes the browser library talks to, the
 * settings it needs from the server, and the two pages around it.
 */
class FrontendAuth
{
    protected static ?Closure $loginView = null;

    protected static ?Closure $completeView = null;

    protected static ?Closure $passwordSignIn = null;

    public function __construct(protected Router $router)
    {
    }

    /**
     * Render the login page. The package registers it as the login route,
     * for guests, and returns whatever the callback returns: an Inertia
     * response, a view, anything a route may return.
     *
     *     FrontendAuth::loginView(fn () => Inertia::render('auth/Login', [
     *         'providers' => FrontendAuth::providers(),
     *     ]));
     */
    public static function loginView(Closure $view): void
    {
        static::$loginView = $view;
    }

    /**
     * Render the page the callback sends the browser to, which runs the
     * browser library's handleCallback().
     */
    public static function completeView(Closure $view): void
    {
        static::$completeView = $view;
    }

    /**
     * @internal
     */
    public static function view(string $page): ?Closure
    {
        return $page === 'login' ? static::$loginView : static::$completeView;
    }

    /**
     * @internal
     */
    public static function flushViews(): void
    {
        static::$loginView = null;
        static::$completeView = null;
    }

    /**
     * Decide which accounts sign in here with a password, on top of the hosts
     * listed in atp-appview.auth.frontend.password_hosts. The check gets the
     * account's DID, its PDS from the DID document, and the entryway that PDS
     * signs its accounts in at, which is the PDS itself unless it sits behind
     * one (Bluesky's PDSes sit behind https://bsky.social):
     *
     *     FrontendAuth::passwordSignIn(fn (string $did, string $pds, string $entryway) => $pds === 'https://pds.example.com');
     *
     * The browser then signs in at the account's PDS with the password and
     * holds the session, as Bluesky's own app does. Pass null to remove the
     * check.
     */
    public static function passwordSignIn(?Closure $check): void
    {
        static::$passwordSignIn = $check;
    }

    /**
     * Whether an account on this PDS, signing in at this entryway, signs in
     * here with a password. A listed host matches either.
     */
    public static function allowsPassword(string $did, string $pds, ?string $entryway = null): bool
    {
        $pds = rtrim($pds, '/');
        $entryway = rtrim($entryway ?? $pds, '/');
        $hosts = array_map(fn (string $host) => rtrim($host, '/'), (array) config('atp-appview.auth.frontend.password_hosts', []));

        if (in_array($pds, $hosts, true) || in_array($entryway, $hosts, true)) {
            return true;
        }

        return static::$passwordSignIn !== null && (bool) (static::$passwordSignIn)($did, $pds, $entryway);
    }

    /**
     * @internal
     */
    public static function flushPasswordSignIn(): void
    {
        static::$passwordSignIn = null;
    }

    public static function enabled(): bool
    {
        return config('atp-appview.auth.mode', 'frontend') === 'frontend'
            && (bool) config('atp-appview.auth.frontend.routes', true);
    }

    /**
     * What the browser needs to start a server session from its own tokens,
     * call XRPC methods and sync the records it writes. Share it with every
     * page, such as through Inertia's shared props. `proxy` says whether a PDS
     * can reach this AppView, so calls go through one, or stay same origin.
     *
     * `signOut` is set on the page after a server sign-out ({@see SignOut}),
     * so the browser signs out too instead of starting a new session.
     *
     * @return array{sessionMethod: string|null, audience: string|null, xrpcPrefix: string, syncRecord: string|null, proxy: bool, realtime: array{authorize: string}|null, signOut: string|null}
     */
    public static function browserConfig(): array
    {
        $request = request();

        return [
            'sessionMethod' => config('atp-appview.auth.frontend.session_method'),
            'audience' => config('atp-client.service_auth.audience'),
            'xrpcPrefix' => '/'.trim((string) config('atp-appview.xrpc.prefix', 'xrpc'), '/'),
            'syncRecord' => config('atp-appview.xrpc.sync_record'),
            'proxy' => app(ServiceIdentity::class)->publishable(),
            // The procedure that lets the browser join its private channel, when the app has realtime.
            'realtime' => RealtimeFeature::on() && filled(config('atp-appview.realtime.xrpc.authorize'))
                ? ['authorize' => config('atp-appview.realtime.xrpc.authorize')]
                : null,
            'signOut' => $request->hasSession() ? $request->session()->get(SignOut::FLASH_KEY) : null,
        ];
    }

    /**
     * The login page's provider buttons, without the servers behind them.
     *
     * @return list<array{key: string, name: string}>
     */
    public static function providers(): array
    {
        return array_values(array_map(
            fn (array $provider) => ['key' => $provider['key'], 'name' => $provider['name']],
            config('atp-appview.auth.frontend.providers', []),
        ));
    }

    public function register(): void
    {
        $this->router
            ->middleware(config('atp-appview.auth.frontend.middleware', ['web']))
            ->prefix(config('atp-appview.auth.frontend.prefix', ''))
            ->name('atp.')
            ->group(function (Router $router) {
                $router->post('oauth/prepare', [OAuthController::class, 'prepare'])->middleware('throttle:20,1')->name('oauth.prepare');
                $router->post('oauth/client-assertion', [OAuthController::class, 'clientAssertion'])->middleware('throttle:60,1')->name('oauth.client-assertion');
                $router->get('oauth/callback', [OAuthController::class, 'callback'])->name('oauth.callback');
                $router->post('oauth/flow', [OAuthController::class, 'flow'])->middleware('throttle:20,1')->name('oauth.flow');
                $router->get('oauth/account', [OAuthController::class, 'account'])->middleware('throttle:30,1')->name('oauth.account');
                $router->post('password/account', [PasswordController::class, 'account'])->middleware('throttle:30,1')->name('password.account');
                $router->post('session', [SessionController::class, 'store'])->middleware('throttle:20,1')->name('session.store');
                $router->delete('session', [SessionController::class, 'destroy'])->name('session.destroy');
            });
    }

    /**
     * The pages an app asked the package to serve. Runs once every provider
     * has booted, since apps set their views in their own providers.
     */
    public function registerViews(): void
    {
        $group = $this->router
            ->middleware(config('atp-appview.auth.frontend.middleware', ['web']))
            ->prefix(config('atp-appview.auth.frontend.prefix', ''));

        if (static::$loginView !== null) {
            $group->get('login', [SignInViewController::class, 'login'])
                ->middleware('guest:'.config('atp-appview.auth.session_guard', 'web'))
                ->name(config('atp-appview.auth.frontend.login_route', 'login'));
        }

        if (static::$completeView !== null) {
            $group->get('login/complete', [SignInViewController::class, 'complete'])
                ->name(config('atp-appview.auth.frontend.complete_route', 'login.complete'));
        }
    }
}
