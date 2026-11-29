<?php

namespace SocialDept\AtpAppview\Tests\Feature\Hosting;

use Illuminate\Filesystem\Filesystem;
use SocialDept\AtpAppview\Hosting\Exceptions\HostException;
use SocialDept\AtpAppview\Hosting\Local\Secrets;

class SecretsTest extends HostingTestCase
{
    public function test_it_makes_the_secrets_once_and_keeps_them(): void
    {
        $path = $this->scratch.'/keys.json';
        $first = new Secrets(new Filesystem(), $path);

        $this->assertFalse($first->exists());
        $key = $first->plcRotationKey();

        $this->assertTrue($first->exists());
        $this->assertSame(0600, fileperms($path) & 0777);
        $this->assertTrue(Secrets::isRotationKey($key));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $first->jwtSecret());

        $second = new Secrets(new Filesystem(), $path);
        $this->assertSame($key, $second->plcRotationKey());
        $this->assertSame($first->adminPassword(), $second->adminPassword());
    }

    public function test_a_configured_admin_password_wins(): void
    {
        $secrets = new Secrets(new Filesystem(), $this->scratch.'/keys.json', 'from-config');

        $this->assertSame('from-config', $secrets->adminPassword());
    }

    public function test_a_broken_file_is_refused(): void
    {
        $path = $this->scratch.'/keys.json';
        mkdir($this->scratch, 0700, true);
        file_put_contents($path, '{"jwt_secret":"x"}');

        $this->expectException(HostException::class);
        $this->expectExceptionMessage('has no admin_password');

        (new Secrets(new Filesystem(), $path))->jwtSecret();
    }

    public function test_rotation_keys_stay_inside_the_curve_order(): void
    {
        $this->assertFalse(Secrets::isRotationKey(str_repeat('0', 64)));
        $this->assertFalse(Secrets::isRotationKey(str_repeat('f', 64)));
        $this->assertFalse(Secrets::isRotationKey('fffffffffffffffffffffffffffffffebaaedce6af48a03bbfd25e8cd0364141'));
        $this->assertTrue(Secrets::isRotationKey('fffffffffffffffffffffffffffffffebaaedce6af48a03bbfd25e8cd0364140'));
        $this->assertFalse(Secrets::isRotationKey('ABC'));
    }
}
