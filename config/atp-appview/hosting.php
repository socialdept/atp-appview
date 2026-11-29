<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Driver
    |--------------------------------------------------------------------------
    |
    | Which driver runs the PDS. "local" runs Bluesky's reference PDS next to
    | this application. Other packages add their own drivers with
    | Host::extend().
    |
    */

    'driver' => env('ATP_APPVIEW_HOSTING_DRIVER', 'local'),

    /*
    |--------------------------------------------------------------------------
    | Addresses
    |--------------------------------------------------------------------------
    |
    | The PDS's public hostname, and the domain user handles live under. Keep
    | both off the application's own domain: handles there show up ahead of
    | the application's own account in search, and dilute its name. Put the
    | hostname under the handle domain, such as pds.example.social for
    | handles like alice.example.social.
    |
    */

    'hostname' => env('ATP_APPVIEW_HOSTING_HOSTNAME'),

    'handle_domain' => env('ATP_APPVIEW_HOSTING_HANDLE_DOMAIN'),

    /*
    |--------------------------------------------------------------------------
    | Password sign-in
    |--------------------------------------------------------------------------
    |
    | With socialdept/atp-appview installed, accounts on this PDS sign in to
    | the application with their password, in the application's own sign-in
    | form. The PDS is added to atp-appview.auth.frontend.password_hosts.
    | Accounts on any other PDS still sign in with OAuth.
    |
    */

    'password_sign_in' => (bool) env('ATP_APPVIEW_HOSTING_PASSWORD_SIGN_IN', true),

    /*
    |--------------------------------------------------------------------------
    | Sign-up
    |--------------------------------------------------------------------------
    |
    | Who can make an account:
    |
    |   open         anyone, including scripts that call the PDS directly
    |   managed      anyone, through this application only: it issues one
    |                single-use invite per sign-up
    |   invite-only  only people someone invited, with codes issued ahead of
    |                time through Host::invites()
    |   closed       nobody, and existing accounts keep working
    |
    | Switching to or from open changes the PDS's own settings, so restart it
    | with appview:host:serve. Invites from a managed sign-up last expires_after
    | minutes, and invites issued ahead of time last invite_expires_after
    | minutes. Schedule appview:host:prune to disable expired ones on the PDS, and to
    | forget them this many days after that.
    |
    */

    'sign_up' => [
        'mode' => env('ATP_APPVIEW_HOSTING_SIGN_UP', 'managed'),
        'expires_after' => (int) env('ATP_APPVIEW_HOSTING_INVITE_EXPIRES_AFTER', 30),
        'invite_expires_after' => (int) env('ATP_APPVIEW_HOSTING_ISSUED_INVITE_EXPIRES_AFTER', 60 * 24 * 7),

        // The application's own OAuth clients. A managed sign-up started from one of them with
        // prompt=create gets its invite filled into the PDS's sign-up form.
        'oauth_clients' => array_values(array_filter([env('ATP_CLIENT_ID'), ...explode(',', (string) env('ATP_APPVIEW_HOSTING_OAUTH_CLIENTS', ''))])),
        'delete_disabled_after_days' => (int) env('ATP_APPVIEW_HOSTING_DELETE_DISABLED_INVITES_AFTER_DAYS', 30),
    ],

    /*
    |--------------------------------------------------------------------------
    | Proxy
    |--------------------------------------------------------------------------
    |
    | The web server sends the PDS requests that have hooks through the
    | application, at this path, and the rest straight to the PDS. appview:host:caddy
    | prints that routing from the hooks below. Hooks run in the order listed.
    |
    */

    'proxy' => [
        'enabled' => (bool) env('ATP_APPVIEW_HOSTING_PROXY', true),

        'path' => env('ATP_APPVIEW_HOSTING_PROXY_PATH', 'atp-appview/pds'),

        'timeout' => (int) env('ATP_APPVIEW_HOSTING_PROXY_TIMEOUT', 30),

        'hooks' => [
            SocialDept\AtpAppview\Hosting\Proxy\Hooks\ReservedHandles::class,
            SocialDept\AtpAppview\Hosting\Proxy\Hooks\BlockDisposableEmail::class,
            SocialDept\AtpAppview\Hosting\Proxy\Hooks\InviteGating::class,
            SocialDept\AtpAppview\Hosting\Proxy\Hooks\OAuthSignUpInvites::class,
            SocialDept\AtpAppview\Hosting\Proxy\Hooks\RecordAccountInviteCodes::class,
            SocialDept\AtpAppview\Hosting\Proxy\Hooks\PrefillSignupInvite::class,
            SocialDept\AtpAppview\Hosting\Proxy\Hooks\RecordEvents::class,
            SocialDept\AtpAppview\Hosting\Proxy\Hooks\AccountEvents::class,
        ],

        // More names nobody can take under the handle domain, such as the application's own name.
        // The reference PDS already reserves about a thousand (admin, support, www and the like).
        'reserved_handles' => [],

        // Email services that hand out throwaway inboxes. A copy of the community
        // list ships with the package, and appview:host:email-domains-update downloads the
        // newest one into `path` on the schedule below (any Laravel frequency
        // method, null to turn it off). `block` adds domains, `allow` accepts
        // domains the list has.
        'disposable_email' => [
            'source' => env('ATP_APPVIEW_HOSTING_DISPOSABLE_EMAIL_SOURCE', 'https://raw.githubusercontent.com/disposable-email-domains/disposable-email-domains/main/disposable_email_blocklist.conf'),
            'path' => env('ATP_APPVIEW_HOSTING_DISPOSABLE_EMAIL_PATH', storage_path('app/atp-appview/hosting/disposable_email_domains.txt')),
            'update' => env('ATP_APPVIEW_HOSTING_DISPOSABLE_EMAIL_UPDATE', 'weekly'),
            'block' => [],
            'allow' => [],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Events
    |--------------------------------------------------------------------------
    |
    | Where events about changes on the PDS (records written, accounts
    | deactivated, handles changed) come from:
    |
    |   proxy     the proxy sees record writes and account changes on their
    |             way to the PDS, and can refuse a write before it happens
    |   firehose  appview:host:listen reads the PDS's firehose, which also carries
    |             changes made around the public hostname and can replay
    |             them. Needs socialdept/atp-signals
    |
    | One source at a time, so no change fires twice.
    |
    */

    'events' => [
        'source' => env('ATP_APPVIEW_HOSTING_EVENTS', 'proxy'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Labels
    |--------------------------------------------------------------------------
    |
    | Labels come over TLS from the endpoint each labeler's DID document
    | names. Turn this on to also check each label's signature against the
    | labeler's #atproto_label key, and drop the ones that fail. It needs
    | socialdept/atp-cbor, which needs ext-gmp.
    |
    */

    'labels' => [
        'verify_signatures' => (bool) env('ATP_APPVIEW_HOSTING_VERIFY_LABEL_SIGNATURES', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Moderation
    |--------------------------------------------------------------------------
    |
    | Rules are moderation as code: classes that listen for events (labels
    | applied, records written, accounts changed) and act through
    | Host::moderation(). Every action is logged with its cause. Add your own
    | rules to the list. The two built in read the settings below, and do
    | nothing while those are empty.
    |
    | Actions: note, takedown, or tag:<name> for a private marker such as
    | tag:review.
    |
    */

    'moderation' => [
        'rules' => [
            SocialDept\AtpAppview\Hosting\Moderation\Rules\ActOnLabels::class,
            SocialDept\AtpAppview\Hosting\Moderation\Rules\CountRecordLabels::class,
        ],

        // Act on a label from a followed labeler, on an account or on one of its records.
        // ['on' => 'account', 'values' => ['!takedown'], 'labelers' => ['did:plc:...'], 'action' => 'takedown']
        'labels' => [],

        // Act on an account once enough of its records carry these labels within `within` minutes.
        // ['values' => ['spam', 'scam'], 'count' => 3, 'within' => 1440, 'action' => 'tag:review']
        'record_counts' => [],
    ],

    /*
    |--------------------------------------------------------------------------
    | Database
    |--------------------------------------------------------------------------
    |
    | The connection for the invites and hosted accounts tables. Null uses the
    | application's default.
    |
    */

    'database' => [
        'connection' => env('ATP_APPVIEW_HOSTING_DB_CONNECTION'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Local Driver
    |--------------------------------------------------------------------------
    |
    | The reference PDS, run as a container by appview:host:serve. It listens only on
    | 127.0.0.1, at the port below, and the web server in front of it routes
    | the public hostname there. Its data and its keys live under the paths
    | below. The keys are made on first start, and losing them loses every
    | account on the PDS, so back them up.
    |
    */

    'local' => [
        'url' => env('ATP_APPVIEW_HOSTING_LOCAL_URL', 'http://127.0.0.1:'.env('ATP_APPVIEW_HOSTING_LOCAL_PORT', 2583)),

        'port' => (int) env('ATP_APPVIEW_HOSTING_LOCAL_PORT', 2583),

        'image' => env('ATP_APPVIEW_HOSTING_LOCAL_IMAGE', 'ghcr.io/bluesky-social/pds:0.4.5044@sha256:26ac2c219014bed23e68db7fd37df10766bf6733cb2269e457f9a57d2d5b1fbc'),

        'container' => env('ATP_APPVIEW_HOSTING_LOCAL_CONTAINER', 'atp-appview-pds'),

        'data_path' => env('ATP_APPVIEW_HOSTING_LOCAL_DATA_PATH', storage_path('app/atp-appview/pds')),

        'keys_path' => env('ATP_APPVIEW_HOSTING_LOCAL_KEYS_PATH', storage_path('app/atp-appview/hosting/keys.json')),

        // Overrides the generated admin password, for a PDS set up before this package.
        'admin_password' => env('ATP_APPVIEW_HOSTING_LOCAL_ADMIN_PASSWORD'),

        'plc_url' => env('ATP_APPVIEW_HOSTING_LOCAL_PLC_URL', 'https://plc.directory'),

        // Relays the PDS asks to crawl it, so the network sees its accounts.
        'crawlers' => array_filter(explode(',', (string) env('ATP_APPVIEW_HOSTING_LOCAL_CRAWLERS', 'https://bsky.network'))),

        'appview' => [
            'url' => env('ATP_APPVIEW_HOSTING_LOCAL_APPVIEW_URL', 'https://api.bsky.app'),
            'did' => env('ATP_APPVIEW_HOSTING_LOCAL_APPVIEW_DID', 'did:web:api.bsky.app'),
        ],

        // SMTP for verification and reset codes, such as smtp://user:pass@smtp.example.com:587.
        'email' => [
            'smtp_url' => env('ATP_APPVIEW_HOSTING_LOCAL_SMTP_URL'),
            'from' => env('ATP_APPVIEW_HOSTING_LOCAL_EMAIL_FROM'),
        ],

        // Lets the PDS run over plain HTTP and trust private addresses. For local development only.
        'dev_mode' => (bool) env('ATP_APPVIEW_HOSTING_LOCAL_DEV_MODE', false),

        // More environment variables for the PDS, passed as they are.
        'environment' => [],

        'timeout' => (int) env('ATP_APPVIEW_HOSTING_LOCAL_TIMEOUT', 10),
    ],

];
