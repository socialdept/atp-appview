<?php

namespace SocialDept\AtpAppview;

use Illuminate\Console\Scheduling\Schedule;
use SocialDept\AtpAppview\Features\AppView;
use SocialDept\AtpAppview\Features\Claims;
use SocialDept\AtpAppview\Features\Feeds;
use SocialDept\AtpAppview\Features\Graph;
use SocialDept\AtpAppview\Features\Hosting;
use SocialDept\AtpAppview\Features\Invites;
use SocialDept\AtpAppview\Features\Moderation;
use SocialDept\AtpAppview\Features\Notifications;
use SocialDept\AtpAppview\Features\Realtime;
use SocialDept\AtpAppview\Features\Search;
use SocialDept\AtpAppview\Features\Spaces;
use SocialDept\AtpAppview\Features\Standing;

/**
 * The features an app turns on, listed in atp-appview.features as Laravel
 * Fortify lists its own:
 *
 *     'features' => [
 *         Features::moderation(),
 *         Features::notifications(['latest' => 5]),
 *         Features::graph(),
 *         Acme\Search\MeilisearchFeature::class,
 *     ],
 *
 * Each helper returns its feature's class name, so the list stays a plain
 * array that config:cache can store. Options are kept under their own key,
 * atp-appview-features, since Laravel replaces the whole atp-appview key
 * with the file's array once the file has run.
 */
class Features
{
    public const OPTIONS = 'atp-appview-features';

    /**
     * Labels and labelers, Tack, policies, self-labels and account actions.
     *
     * @param  array<string, mixed>  $options  Over atp-appview.moderation
     */
    public static function moderation(array $options = []): string
    {
        return static::feature(Moderation::class, $options);
    }

    /**
     * Notifications: reasons, notifiers, grouping, preferences and the XRPC
     * methods.
     *
     * @param  array<string, mixed>  $options  Over atp-appview.notifications
     */
    public static function notifications(array $options = []): string
    {
        return static::feature(Notifications::class, $options);
    }

    /**
     * The social graph: follows, blocks and mutes.
     *
     * @param  array<string, mixed>  $options  Over atp-appview.graph
     */
    public static function graph(array $options = []): string
    {
        return static::feature(Graph::class, $options);
    }

    /**
     * Custom feeds in the shapes of Bluesky's feed generators.
     *
     * @param  array<string, mixed>  $options  Over atp-appview.feeds
     */
    public static function feeds(array $options = []): string
    {
        return static::feature(Feeds::class, $options);
    }

    /**
     * Search over records and the accounts the index holds.
     *
     * @param  array<string, mixed>  $options  Over atp-appview.search
     */
    public static function search(array $options = []): string
    {
        return static::feature(Search::class, $options);
    }

    /**
     * Standing: metrics, verification and scores for accounts and records.
     *
     * @param  array<string, mixed>  $options  Over atp-appview.standing
     */
    public static function standing(array $options = []): string
    {
        return static::feature(Standing::class, $options);
    }

    /**
     * Claims: verdicts on the claims records make, checked per collection
     * and optionally inherited from a parent record.
     *
     * @param  array<string, mixed>  $options  Over atp-appview.claims
     */
    public static function claims(array $options = []): string
    {
        return static::feature(Claims::class, $options);
    }

    /**
     * Realtime: pings over Laravel broadcasting when records and
     * notifications change.
     *
     * @param  array<string, mixed>  $options  Over atp-appview.realtime
     */
    public static function realtime(array $options = []): string
    {
        return static::feature(Realtime::class, $options);
    }

    /**
     * Spaces: a copy of the permissioned spaces the app follows, synced
     * from each member's PDS and kept apart from the public index.
     *
     * @param  array<string, mixed>  $options  Over atp-appview.spaces
     */
    public static function spaces(array $options = []): string
    {
        return static::feature(Spaces::class, $options);
    }

    /**
     * Hosting the app's own users' accounts on a PDS it runs: sign-up and
     * invites, request hooks, events, labels and moderation.
     *
     * @param  array<string, mixed>  $options  Over atp-appview.hosting
     */
    public static function hosting(array $options = []): string
    {
        return static::feature(Hosting::class, $options);
    }

    /**
     * Kept so a features list from v0.4.15 still loads. Invites are part of
     * auth now, configured under atp-appview.auth.invites.
     *
     * @deprecated
     *
     * @param  array<string, mixed>  $options  Ignored
     */
    public static function invites(array $options = []): string
    {
        return static::feature(Invites::class, $options);
    }

    /**
     * Any feature by class name, with options for its config section.
     *
     * @param  class-string  $class
     * @param  array<string, mixed>  $options
     */
    public static function feature(string $class, array $options = []): string
    {
        if ($options !== []) {
            config([static::OPTIONS.'.'.$class => $options]);
        }

        return $class;
    }

    /**
     * The features turned on, by class name.
     *
     * @return array<int, string>
     */
    public static function all(): array
    {
        return array_values(array_unique((array) config('atp-appview.features', [])));
    }

    public static function enabled(string $feature): bool
    {
        return in_array($feature, static::all(), true);
    }

    /**
     * Register what every enabled feature recommends scheduling. Call it
     * from routes/console.php to opt in, or schedule the commands yourself.
     */
    public static function schedule(?Schedule $schedule = null): void
    {
        $schedule ??= app(Schedule::class);

        foreach (app(AppView::class)->scheduleCallbacks() as $callback) {
            $callback($schedule);
        }
    }
}
