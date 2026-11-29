<?php

namespace SocialDept\AtpAppview\Tests\Feature\Hosting;

use phpseclib3\Crypt\EC;
use phpseclib3\Crypt\EC\PrivateKey;
use phpseclib3\Math\BigInteger;
use SocialDept\AtpAppview\Facades\Host;
use SocialDept\AtpAppview\Hosting\Models\HostedAccount;
use SocialDept\AtpAppview\Hosting\Models\Label;
use SocialDept\AtpAppview\Hosting\Models\Labeler;
use SocialDept\AtpCbor\Core\CBOR;
use SocialDept\AtpSupport\Crypto\Base58;
use SocialDept\AtpSupport\Crypto\DidKey;
use SocialDept\AtpSupport\Data\DidDocument;
use SocialDept\AtpSupport\Resolver;

class LabelSignaturesTest extends HostingTestCase
{
    private const MOD = 'did:plc:moderation';

    private PrivateKey $key;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app['config']->set('atp-appview.hosting.labels.verify_signatures', true);
        $this->key = EC::createKey('secp256k1');
        HostedAccount::create(['did' => 'did:plc:alice']);
        Labeler::create(['did' => self::MOD, 'endpoint' => 'https://mod.example.test', 'key' => self::didKey($this->key)]);
    }

    private static function didKey(PrivateKey $key): string
    {
        $point = $key->getPublicKey()->getEncodedCoordinates();

        return 'did:key:z'.Base58::encode(DidKey::SECP256K1_PREFIX.chr(0x02 | (ord($point[64]) & 1)).substr($point, 1, 32));
    }

    /**
     * A label signed as a labeler signs it: low-S, over DAG-CBOR without sig.
     */
    private function signed(string $val, ?PrivateKey $key = null, bool $json = false): array
    {
        $label = ['ver' => 1, 'src' => self::MOD, 'uri' => 'did:plc:alice', 'val' => $val, 'neg' => false, 'cts' => '2026-11-28T10:00:00.000Z'];
        $order = new BigInteger('FFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFEBAAEDCE6AF48A03BBFD25E8CD0364141', 16);
        [$half] = $order->divide(new BigInteger(2));
        $signature = ($key ?? $this->key)->withSignatureFormat('Raw')->withHash('sha256')->sign(CBOR::encode($label));
        $s = $signature['s']->compare($half) > 0 ? $order->subtract($signature['s']) : $signature['s'];
        $sig = str_pad($signature['r']->toBytes(), 32, "\0", STR_PAD_LEFT).str_pad($s->toBytes(), 32, "\0", STR_PAD_LEFT);

        return $label + ['sig' => $json ? ['$bytes' => base64_encode($sig)] : $sig];
    }

    public function test_labels_with_good_signatures_are_kept_from_streams_and_json(): void
    {
        $result = Host::labels()->apply(self::MOD, [$this->signed('spam'), $this->signed('scam', json: true)]);

        $this->assertSame(['applied' => 2, 'removed' => 0], $result);
    }

    public function test_forged_and_unsigned_labels_are_dropped(): void
    {
        $this->mock(Resolver::class)->shouldReceive('resolveDid')->once()->andReturn(DidDocument::fromArray([
            'id' => self::MOD,
            'verificationMethod' => [['id' => '#atproto_label', 'type' => 'Multikey', 'publicKeyMultibase' => substr(self::didKey($this->key), 8)]],
        ]));
        $unsigned = $this->signed('rude');
        unset($unsigned['sig']);

        $result = Host::labels()->apply(self::MOD, [$this->signed('spam', EC::createKey('secp256k1')), $unsigned]);

        $this->assertSame(['applied' => 0, 'removed' => 0], $result);
        $this->assertSame(0, Label::count());
    }

    public function test_a_rotated_key_is_looked_up_once(): void
    {
        $rotated = EC::createKey('secp256k1');
        $this->mock(Resolver::class)->shouldReceive('resolveDid')->once()->andReturn(DidDocument::fromArray([
            'id' => self::MOD,
            'verificationMethod' => [['id' => '#atproto_label', 'type' => 'Multikey', 'publicKeyMultibase' => substr(self::didKey($rotated), 8)]],
        ]));

        $result = Host::labels()->apply(self::MOD, [$this->signed('spam', $rotated), $this->signed('scam', $rotated)]);

        $this->assertSame(2, $result['applied']);
        $this->assertSame(self::didKey($rotated), Labeler::find(self::MOD)->key);
    }

    public function test_with_the_check_off_signatures_are_not_read(): void
    {
        $this->app['config']->set('atp-appview.hosting.labels.verify_signatures', false);

        $this->assertSame(1, Host::labels()->apply(self::MOD, [$this->signed('spam', EC::createKey('secp256k1'))])['applied']);
    }
}
