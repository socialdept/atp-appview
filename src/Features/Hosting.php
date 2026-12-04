<?php

namespace SocialDept\AtpAppview\Features;

use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Routing\Router;
use LogicException;
use ReflectionClass;
use SocialDept\AtpAppview\Features;
use SocialDept\AtpAppview\Hosting\Console\CaddyCommand;
use SocialDept\AtpAppview\Hosting\Console\EmailDomainsUpdateCommand;
use SocialDept\AtpAppview\Hosting\Console\LabelersCommand;
use SocialDept\AtpAppview\Hosting\Console\LabelsBackfillCommand;
use SocialDept\AtpAppview\Hosting\Console\LabelsCommand;
use SocialDept\AtpAppview\Hosting\Console\ListenCommand;
use SocialDept\AtpAppview\Hosting\Console\NginxCommand;
use SocialDept\AtpAppview\Hosting\Console\PruneCommand;
use SocialDept\AtpAppview\Hosting\Console\ServeCommand;
use SocialDept\AtpAppview\Hosting\Console\StopCommand;
use SocialDept\AtpAppview\Hosting\Console\SyncCommand;
use SocialDept\AtpAppview\Hosting\Enums\SignUpMode;
use SocialDept\AtpAppview\Hosting\Events\AccountDeactivated;
use SocialDept\AtpAppview\Hosting\Exceptions\HostException;
use SocialDept\AtpAppview\Hosting\Firehose\Cursor;
use SocialDept\AtpAppview\Hosting\HostManager;
use SocialDept\AtpAppview\Hosting\Local\AdminClient;
use SocialDept\AtpAppview\Hosting\Local\DockerRunner;
use SocialDept\AtpAppview\Hosting\Local\PdsEnvironment;
use SocialDept\AtpAppview\Hosting\Local\Secrets;
use SocialDept\AtpAppview\Hosting\Moderation\Rule;
use SocialDept\AtpAppview\Hosting\Pds\HostedPdsDriver;
use SocialDept\AtpAppview\Hosting\Proxy\Hooks;
use SocialDept\AtpAppview\Hosting\Proxy\Hooks\PrefillSignupInvite;
use SocialDept\AtpAppview\Hosting\Proxy\ProxyController;
use SocialDept\AtpAppview\Hosting\Support\DisposableEmailDomains;
use SocialDept\AtpAppview\Invites\Invites as InvitesService;

/**
 * Hosting the app's own users' accounts on a PDS it runs: Bluesky's
 * reference PDS in Docker next to the app, sign-up behind the app's own
 * rules and invites, request hooks on chosen PDS methods, events for what
 * changes on the PDS, labels from followed labelers, and logged moderation
 * of accounts, records and blobs. Adds the atp_host_* tables, the
 * appview:host:* commands, the proxy routes the web server sends hooked
 * methods to, and the PDS to atp-appview.auth.frontend.password_hosts and
 * atp-appview.pds.hosts, so the rest of the package treats its accounts as
 * hosted here.
 *
 * Off, no PDS is run or proxied, and the Host facade has nothing to drive.
 */
class Hosting implements Feature
{
    public function requires(): array
    {
        return [];
    }

    public function register(AppView $appview): void
    {
        $appview
            // Options given to Features::hosting() go over atp-appview.hosting.
            ->config('hosting')
            ->migrations(__DIR__.'/../../database/migrations/hosting')
            ->commands([
                CaddyCommand::class,
                EmailDomainsUpdateCommand::class,
                \SocialDept\AtpAppview\Hosting\Console\InvitesSyncCommand::class,
                LabelersCommand::class,
                LabelsBackfillCommand::class,
                LabelsCommand::class,
                ListenCommand::class,
                NginxCommand::class,
                PruneCommand::class,
                ServeCommand::class,
                StopCommand::class,
                SyncCommand::class,
            ])
            ->routes(fn (Router $router) => self::proxyRoutes($router))
            ->schedule(function (Schedule $schedule) {
                $schedule->command('appview:host:prune')->daily()->withoutOverlapping()->onOneServer();

                $frequency = config('atp-appview.hosting.proxy.disposable_email.update');

                if (is_string($frequency) && $frequency !== '' && method_exists(ScheduledEvent::class, $frequency)) {
                    $schedule->command('appview:host:email-domains-update')->{$frequency}()->withoutOverlapping()->onOneServer();
                }
            });

        // A deleted account stays in the invite tree, and its available codes are disabled.
        $appview->listen(AccountDeactivated::class, function (AccountDeactivated $event) {
            if ($event->status === 'deleted') {
                app(InvitesService::class)->disableHeldBy($event->did);
            }
        });

        self::bind(app());
        self::listenForRules($appview);
        self::allowPasswordSignIn();
        self::listAsHost();
    }

    /**
     * The services behind the Host facade, each reading its config when first made.
     */
    public static function bind(Application $app): void
    {
        $app->singleton(Secrets::class, fn ($app) => new Secrets(
            $app->make(Filesystem::class),
            (string) $app['config']['atp-appview.hosting.local.keys_path'],
            $app['config']['atp-appview.hosting.local.admin_password'],
        ));

        $app->singleton(AdminClient::class, fn ($app) => new AdminClient(
            $app->make(HttpFactory::class),
            (string) $app['config']['atp-appview.hosting.local.url'],
            $app->make(Secrets::class),
            (int) $app['config']['atp-appview.hosting.local.timeout'],
        ));

        $app->singleton(PdsEnvironment::class, fn ($app) => new PdsEnvironment(
            (array) $app['config']['atp-appview.hosting.local'],
            $app['config']['atp-appview.hosting.hostname'],
            $app['config']['atp-appview.hosting.handle_domain'],
            $app->make(Secrets::class),
            SignUpMode::fromConfig($app['config']['atp-appview.hosting.sign_up.mode']),
        ));

        $app->singleton(DockerRunner::class, fn ($app) => new DockerRunner(
            $app->make(Filesystem::class),
            $app->make(PdsEnvironment::class),
            (array) $app['config']['atp-appview.hosting.local'],
        ));

        $app->singleton(HostManager::class, fn ($app) => new HostManager($app));

        $app->bind(Cursor::class, fn ($app) => new Cursor('firehose', $app['config']['atp-appview.hosting.database.connection']));

        $app->singleton(DisposableEmailDomains::class, fn ($app) => new DisposableEmailDomains(
            __DIR__.'/../../resources/hosting/disposable_email_domains.txt',
            $app['config']['atp-appview.hosting.proxy.disposable_email.path'],
            array_values((array) $app['config']['atp-appview.hosting.proxy.disposable_email.block']),
            array_map('strtolower', array_values((array) $app['config']['atp-appview.hosting.proxy.disposable_email.allow'])),
        ));

        $app->singleton(Hooks::class, fn ($app) => new Hooks($app, (array) $app['config']['atp-appview.hosting.proxy.hooks']));

        $app->bind(ProxyController::class, fn ($app) => new ProxyController(
            $app->make(Hooks::class),
            $app->make(HttpFactory::class),
            (string) $app['config']['atp-appview.hosting.local.url'],
            (string) $app['config']['atp-appview.hosting.hostname'],
            (int) $app['config']['atp-appview.hosting.proxy.timeout'],
        ));
    }

    /**
     * The routes the web server sends hooked PDS methods to. They take no
     * session, cookie or CSRF middleware, so the PDS's own cookies pass
     * through untouched.
     */
    public static function proxyRoutes(Router $router): void
    {
        if (! config('atp-appview.hosting.proxy.enabled')) {
            return;
        }

        $prefix = trim((string) config('atp-appview.hosting.proxy.path'), '/');

        $router->get($prefix.PrefillSignupInvite::SCRIPT_PATH, fn () => response(
            (string) file_get_contents(__DIR__.'/../../resources/hosting/signup-invite.js'),
            200,
            ['Content-Type' => 'text/javascript; charset=utf-8', 'Cache-Control' => 'public, max-age=3600'],
        ))->name('atp-appview.hosting.signup-invite');

        $router->any($prefix.'/{path}', ProxyController::class)
            ->where('path', '.*')
            ->name('atp-appview.hosting.proxy');
    }

    /**
     * Each moderation rule listens for the events it names, and is made
     * fresh from the container for each event.
     */
    private static function listenForRules(AppView $appview): void
    {
        foreach ((array) config('atp-appview.hosting.moderation.rules') as $class) {
            if (! is_string($class) || ! is_subclass_of($class, Rule::class)) {
                throw new HostException("{$class} in atp-appview.hosting.moderation.rules does not extend ".Rule::class.'.');
            }

            // events() names classes, so it is read without building the rule's dependencies.
            $events = (new ReflectionClass($class))->newInstanceWithoutConstructor()->events();

            foreach ($events as $event) {
                $appview->listen($event, fn (object $fired) => app($class)->handle($fired));
            }
        }
    }

    /**
     * Lists the PDS with the password sign-in, so its accounts sign in with
     * their password in the app's own form, after any hosts the app lists itself.
     */
    private static function allowPasswordSignIn(): void
    {
        $hostname = (string) config('atp-appview.hosting.hostname');

        if (! config('atp-appview.hosting.password_sign_in') || $hostname === '') {
            return;
        }

        $key = 'atp-appview.auth.frontend.password_hosts';
        config()->set($key, array_values(array_unique([...(array) config($key, []), 'https://'.$hostname])));
    }

    /**
     * Lists the PDS in atp-appview.pds.hosts with the hosted driver, so its
     * accounts count as hosted here everywhere the package asks. A host the
     * app lists for the same URL is kept as it is.
     */
    private static function listAsHost(): void
    {
        $hostname = (string) config('atp-appview.hosting.hostname');

        if ($hostname === '') {
            return;
        }

        $url = 'https://'.$hostname;
        $hosts = array_values((array) config('atp-appview.pds.hosts', []));

        foreach ($hosts as $host) {
            if (is_array($host) && strtolower(rtrim((string) ($host['url'] ?? ''), '/')) === strtolower($url)) {
                return;
            }
        }

        config()->set('atp-appview.pds.drivers.hosted', HostedPdsDriver::class);
        config()->set('atp-appview.pds.hosts', [...$hosts, ['driver' => 'hosted', 'url' => $url]]);
    }

    public static function on(): bool
    {
        return Features::enabled(self::class);
    }

    /**
     * Whether a PDS is served here: the feature is on and has a hostname.
     * Code that asks the PDS for something checks this, not on(), so an app
     * with the feature listed but no PDS set up keeps working without it.
     */
    public static function serving(): bool
    {
        return self::on() && trim((string) config('atp-appview.hosting.hostname')) !== '';
    }

    /**
     * @throws LogicException when the feature is off
     */
    public static function ensureOn(): void
    {
        if (! self::on()) {
            throw new LogicException('This needs the hosting feature: add Features::hosting() to atp-appview.features.');
        }
    }
}
