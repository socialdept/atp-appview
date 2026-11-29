<?php

namespace SocialDept\AtpAppview\Hosting\Labels;

use Illuminate\Support\Facades\Log;
use SocialDept\AtpAppview\Hosting\Exceptions\HostException;
use SocialDept\AtpAppview\Hosting\Models\Labeler;
use SocialDept\AtpCbor\Core\CBOR;
use SocialDept\AtpSupport\Crypto\SignatureVerifier;
use SocialDept\AtpSupport\Resolver;
use Throwable;

/**
 * Checks a label against its labeler's #atproto_label key, over the label as
 * the labeler signed it: every field but sig, encoded as DAG-CBOR. The same
 * check atp-appview runs.
 *
 * When a label fails, the key is looked up again in case it was rotated, at
 * most every ten minutes per labeler.
 */
class LabelVerifier
{
    private const REKEY_SECONDS = 600;

    /** @var array<string, int> */
    private array $rekeyedAt = [];

    private SignatureVerifier $verifier;

    public function __construct(
        private readonly Resolver $resolver,
    ) {
        if (! class_exists(CBOR::class)) {
            throw new HostException('Checking label signatures needs socialdept/atp-cbor, which needs ext-gmp. Install it with composer require socialdept/atp-cbor, or turn off atp-appview.hosting.labels.verify_signatures.');
        }

        $this->verifier = new SignatureVerifier();
    }

    /**
     * @param  array<string, mixed>  $label  With sig as raw bytes, or as {"$bytes": base64} from JSON
     */
    public function verify(Labeler $labeler, array $label): bool
    {
        $sig = $label['sig'] ?? null;
        unset($label['sig']);

        if (is_array($sig)) {
            $sig = base64_decode((string) ($sig['$bytes'] ?? ''), true);
        }

        if (! is_string($sig) || $sig === '') {
            return $this->drop($labeler, $label, 'it has no signature');
        }

        $bytes = CBOR::encode($label);

        if ($labeler->key && $this->verifier->verify($labeler->key, $bytes, $sig)) {
            return true;
        }

        if (time() - ($this->rekeyedAt[$labeler->did] ?? 0) < self::REKEY_SECONDS) {
            return $this->drop($labeler, $label, 'its signature does not verify');
        }

        $this->rekeyedAt[$labeler->did] = time();

        try {
            $key = $this->resolver->resolveDid($labeler->did, false)->getSigningKey('#atproto_label');
        } catch (Throwable $e) {
            Log::warning("atp-appview could not look up {$labeler->did}'s label key: {$e->getMessage()}");

            return false;
        }

        if ($key && $key !== $labeler->key) {
            $labeler->forceFill(['key' => $key])->save();
        }

        return ($key && $this->verifier->verify($key, $bytes, $sig)) || $this->drop($labeler, $label, 'its signature does not verify');
    }

    /**
     * @param  array<string, mixed>  $label
     */
    private function drop(Labeler $labeler, array $label, string $why): bool
    {
        Log::warning("atp-appview dropped a label from {$labeler->did} because {$why}.", ['uri' => $label['uri'] ?? null, 'val' => $label['val'] ?? null]);

        return false;
    }
}
