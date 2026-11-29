<?php

namespace SocialDept\AtpAppview\Hosting\Labels;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use SocialDept\AtpAppview\Hosting\Events\LabelApplied;
use SocialDept\AtpAppview\Hosting\Events\LabelRemoved;
use SocialDept\AtpAppview\Hosting\Exceptions\HostException;
use SocialDept\AtpAppview\Hosting\Models\HostedAccount;
use SocialDept\AtpAppview\Hosting\Models\Label;
use SocialDept\AtpAppview\Hosting\Models\Labeler;
use SocialDept\AtpSupport\Resolver;
use Throwable;

/**
 * The labelers the operator follows, and the labels they hold on the PDS's
 * accounts and records. Labels about anyone else are dropped as they arrive.
 *
 * Labels are read over TLS from the endpoint each labeler's DID document
 * names. With atp-appview.hosting.labels.verify_signatures on, each label's signature
 * is also checked against the labeler's #atproto_label key (LabelVerifier).
 */
class Labels
{
    public function __construct(
        private readonly Resolver $resolver,
        private readonly Factory $http,
    ) {
    }

    /**
     * Follow a labeler, found by its DID document's #atproto_labeler service.
     */
    public function follow(string $did): Labeler
    {
        [$endpoint, $key] = $this->service($did);

        return Labeler::query()->updateOrCreate(['did' => $did], ['endpoint' => $endpoint, 'key' => $key]);
    }

    /**
     * Stop following a labeler, and forget its labels.
     */
    public function unfollow(string $did): void
    {
        Label::query()->where('src', $did)->delete();
        Labeler::query()->whereKey($did)->delete();
    }

    /**
     * @return Collection<int, Labeler>
     */
    public function labelers(): Collection
    {
        return Labeler::query()->orderBy('did')->get();
    }

    /**
     * Current labels on an account and its records, from every followed labeler.
     *
     * @return Collection<int, Label>
     */
    public function for(string $did): Collection
    {
        return Label::query()->current()->where('did', $did)->orderByDesc('cts')->get();
    }

    /**
     * How many labels with these values an account holds, on itself (`account`),
     * on its records (`records`), or both (`all`), since a time if given. Each
     * record counts once per value, whichever labelers put it there.
     *
     * @param  list<string>  $values
     */
    public function count(string $did, array $values, ?DateTimeInterface $since = null, string $on = 'records'): int
    {
        $query = Label::query()->current()->where('did', $did)->whereIn('val', $values);

        match ($on) {
            'account' => $query->whereColumn('uri', 'did'),
            'records' => $query->whereColumn('uri', '!=', 'did'),
            'all' => null,
            default => throw new HostException("Count labels on account, records or all, not \"{$on}\"."),
        };

        if ($since) {
            $query->where('cts', '>=', $since);
        }

        return DB::connection((new Label())->getConnectionName())->query()->fromSub($query->select('uri', 'val')->distinct(), 'labels')->count();
    }

    /**
     * Stores the labels one labeler sent, keeping only those about the PDS's
     * accounts and their records, and fires LabelApplied and LabelRemoved.
     *
     * @param  list<array<string, mixed>>  $labels  As the labeler sent them
     * @return array{applied: int, removed: int}
     */
    public function apply(string $labeler, array $labels): array
    {
        $subjects = [];

        foreach ($labels as $i => $label) {
            if (! is_array($label) || ($label['src'] ?? null) !== $labeler || ! is_string($label['val'] ?? null)) {
                unset($labels[$i]);

                continue;
            }

            $subjects[$i] = self::subject((string) ($label['uri'] ?? ''));
        }

        $known = HostedAccount::query()->whereIn('did', array_values(array_unique(array_filter($subjects))))->pluck('did')->flip();
        $applied = $removed = 0;
        $verifier = config('atp-appview.hosting.labels.verify_signatures') ? app(LabelVerifier::class) : null;
        $source = $verifier ? Labeler::query()->find($labeler) : null;

        foreach ($labels as $i => $label) {
            $did = $subjects[$i] ?? null;

            if ($did === null || ! $known->has($did)) {
                continue;
            }

            // Checked only for labels about the PDS's accounts, which is a small part of a labeler's stream.
            if ($verifier && (! $source || ! $verifier->verify($source, $label))) {
                continue;
            }

            $key = ['src' => $labeler, 'uri' => (string) $label['uri'], 'val' => (string) $label['val']];
            $existing = Label::query()->where($key)->first();
            $cts = self::time($label['cts'] ?? null) ?? CarbonImmutable::now();
            $exp = self::time($label['exp'] ?? null);

            if ($existing && $existing->cts->greaterThan($cts)) {
                continue;
            }

            if (($label['neg'] ?? false) === true || ($exp && $exp->isPast())) {
                if ($existing) {
                    $existing->delete();
                    Event::dispatch(new LabelRemoved($existing));
                    $removed++;
                }

                continue;
            }

            $model = $existing ?? new Label($key + ['did' => $did]);
            $model->fill(['cid' => isset($label['cid']) ? (string) $label['cid'] : null, 'cts' => $cts, 'exp' => $exp])->save();

            if (! $existing) {
                Event::dispatch(new LabelApplied($model));
                $applied++;
            }
        }

        return ['applied' => $applied, 'removed' => $removed];
    }

    /**
     * Fetches the labels followed labelers already hold on the PDS's accounts
     * and their records, with queryLabels. Labelers that refuse wildcard
     * patterns are asked about accounts only, and that is remembered.
     *
     * @return array{applied: int, removed: int}
     */
    public function backfill(?string $only = null): array
    {
        $total = ['applied' => 0, 'removed' => 0];

        foreach ($this->labelers() as $labeler) {
            if ($only !== null && $labeler->did !== $only) {
                continue;
            }

            HostedAccount::query()->orderBy('did')->select('did')->chunk(25, function ($accounts) use ($labeler, &$total) {
                foreach ($this->query($labeler, $accounts->pluck('did')->all()) as $page) {
                    $result = $this->apply($labeler->did, $page);
                    $total['applied'] += $result['applied'];
                    $total['removed'] += $result['removed'];
                }
            });
        }

        return $total;
    }

    /**
     * @param  list<string>  $dids
     * @return iterable<list<array<string, mixed>>>
     */
    private function query(Labeler $labeler, array $dids): iterable
    {
        $patterns = $labeler->wildcards === false ? $dids : [...$dids, ...array_map(fn ($did) => "at://{$did}/*", $dids)];
        $cursor = null;

        while (true) {
            $query = implode('&', [
                ...array_map(fn ($pattern) => 'uriPatterns='.rawurlencode($pattern), $patterns),
                'sources='.rawurlencode($labeler->did),
                'limit=250',
                ...($cursor ? ['cursor='.rawurlencode($cursor)] : []),
            ]);
            $response = $this->http->timeout(15)->acceptJson()->get(rtrim($labeler->endpoint, '/').'/xrpc/com.atproto.label.queryLabels?'.$query);

            if ($response->status() === 400 && $labeler->wildcards !== false && count($patterns) > count($dids)) {
                // Bluesky's labeler and Ozone refuse wildcards unless set up to allow them. Ask about the accounts alone.
                $labeler->forceFill(['wildcards' => false])->save();
                $patterns = $dids;
                $cursor = null;

                continue;
            }

            if ($response->failed()) {
                throw new HostException("{$labeler->did} answered queryLabels with {$response->status()}.");
            }

            if ($labeler->wildcards === null) {
                $labeler->forceFill(['wildcards' => true])->save();
            }

            $labels = array_values(array_filter((array) $response->json('labels', []), 'is_array'));
            yield $labels;

            $cursor = $response->json('cursor');

            if (! is_string($cursor) || $cursor === '' || $labels === []) {
                return;
            }
        }
    }

    /**
     * @return array{0: string, 1: string|null}  The labeler's endpoint, and its #atproto_label key
     */
    private function service(string $did): array
    {
        try {
            $document = $this->resolver->resolveDid($did, false);
        } catch (Throwable $e) {
            throw new HostException("{$did} could not be resolved: {$e->getMessage()}");
        }

        foreach ($document->service as $service) {
            $id = (string) ($service['id'] ?? '');

            if (($id === '#atproto_labeler' || str_ends_with($id, '#atproto_labeler')) && is_string($service['serviceEndpoint'] ?? null)) {
                return [rtrim($service['serviceEndpoint'], '/'), $document->getSigningKey('#atproto_label')];
            }
        }

        throw new HostException("{$did} is not a labeler: its DID document has no #atproto_labeler service.");
    }

    /**
     * The account a label's subject belongs to: the DID itself, or a record's repo.
     */
    public static function subject(string $uri): ?string
    {
        if (str_starts_with($uri, 'did:')) {
            return $uri;
        }

        return preg_match('#^at://(did:[a-z]+:[A-Za-z0-9._:%-]+)(?:/|$)#', $uri, $match) ? $match[1] : null;
    }

    private static function time(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value);
        } catch (Throwable) {
            return null;
        }
    }
}
