<?php

namespace SocialDept\AtpAppview\Hosting\Local;

use Illuminate\Filesystem\Filesystem;
use SocialDept\AtpAppview\Hosting\Exceptions\HostException;

/**
 * The PDS's three secrets, made once and kept in one JSON file: the JWT
 * secret that signs sessions, the admin password, and the PLC rotation key
 * that controls every did:plc on the PDS. Losing the file loses control of
 * those identities, so it is written readable by its owner only.
 */
class Secrets
{
    /** The order of the secp256k1 group. A private key must be below it. */
    private const SECP256K1_ORDER = 'fffffffffffffffffffffffffffffffebaaedce6af48a03bbfd25e8cd0364141';

    /** @var array{jwt_secret: string, admin_password: string, plc_rotation_key: string}|null */
    private ?array $values = null;

    public function __construct(
        private readonly Filesystem $files,
        private readonly string $path,
        private readonly ?string $adminPasswordOverride = null,
    ) {
    }

    public function jwtSecret(): string
    {
        return $this->load()['jwt_secret'];
    }

    public function adminPassword(): string
    {
        return $this->adminPasswordOverride ?: $this->load()['admin_password'];
    }

    public function plcRotationKey(): string
    {
        return $this->load()['plc_rotation_key'];
    }

    public function exists(): bool
    {
        return $this->files->exists($this->path);
    }

    public function path(): string
    {
        return $this->path;
    }

    /**
     * @return array{jwt_secret: string, admin_password: string, plc_rotation_key: string}
     */
    private function load(): array
    {
        if ($this->values !== null) {
            return $this->values;
        }

        if (! $this->exists()) {
            return $this->values = $this->create();
        }

        $values = json_decode((string) $this->files->get($this->path), true);

        foreach (['jwt_secret', 'admin_password', 'plc_rotation_key'] as $key) {
            if (! is_array($values) || ! is_string($values[$key] ?? null) || $values[$key] === '') {
                throw new HostException("The PDS secrets file at {$this->path} has no {$key}.");
            }
        }

        return $this->values = $values;
    }

    /**
     * @return array{jwt_secret: string, admin_password: string, plc_rotation_key: string}
     */
    private function create(): array
    {
        $values = [
            'jwt_secret' => bin2hex(random_bytes(16)),
            'admin_password' => bin2hex(random_bytes(16)),
            'plc_rotation_key' => self::newRotationKey(),
        ];

        $this->files->ensureDirectoryExists(dirname($this->path), 0700);
        $this->files->put($this->path, json_encode($values, JSON_PRETTY_PRINT)."\n");
        $this->files->chmod($this->path, 0600);

        return $values;
    }

    /**
     * A secp256k1 private key as 64 hex characters, in the range 1 to n - 1.
     */
    public static function newRotationKey(): string
    {
        do {
            $key = bin2hex(random_bytes(32));
        } while (! self::isRotationKey($key));

        return $key;
    }

    public static function isRotationKey(string $key): bool
    {
        return preg_match('/^[0-9a-f]{64}$/', $key) === 1
            && $key !== str_repeat('0', 64)
            && strcmp($key, self::SECP256K1_ORDER) < 0;
    }
}
