<?php

namespace Elcreator\aPaywall\Downloads;

/**
 * Signed, expiring download tokens: `<payload>.<signature>`, both base64url. The payload names the
 * user, the SKU and a file key of the configuration, never a path. A token proves only that the site
 * issued it; whether the user may still download is checked on every request.
 */
final class LinkSigner
{
    public const PATTERN = '[A-Za-z0-9_-]{1,400}\.[A-Za-z0-9_-]{43}';
    private const MAX = 460;

    /**
     * @param DownloadKey|\Closure(): string $key
     * @param \Closure(): int|null $clock unix time
     */
    public function __construct(private DownloadKey|\Closure $key, private readonly ?\Closure $clock = null)
    {
    }

    public function token(int $userId, string $sku, string $fileKey, int $ttlSeconds): string
    {
        $payload = self::encode(json_encode(
            ['v' => 1, 'u' => $userId, 's' => $sku, 'f' => $fileKey, 'x' => $this->now() + max(1, $ttlSeconds)],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
        ));

        return $payload . '.' . $this->sign($payload);
    }

    /** @return array{user: int, sku: string, file: string, expires: int}|null null for a foreign, altered, malformed or expired token */
    public function verify(#[\SensitiveParameter] string $token): ?array
    {
        $parts = strlen($token) <= self::MAX ? explode('.', $token) : [];

        if (count($parts) !== 2 || !hash_equals($this->sign($parts[0]), $parts[1])) {
            return null;
        }

        $data = json_decode((string) self::decode($parts[0]), true);

        if (!is_array($data) || ($data['v'] ?? null) !== 1 || !is_int($data['x'] ?? null) || $data['x'] < $this->now()
            || !is_int($data['u'] ?? null) || $data['u'] <= 0 || !is_string($data['s'] ?? null) || !is_string($data['f'] ?? null)) {
            return null;
        }

        return ['user' => $data['u'], 'sku' => $data['s'], 'file' => $data['f'], 'expires' => $data['x']];
    }

    private function sign(string $payload): string
    {
        $key = $this->key instanceof \Closure ? ($this->key)() : $this->key->bytes();

        return self::encode(hash_hmac('sha256', 'apaywall-download.' . $payload, $key, true));
    }

    private function now(): int
    {
        return $this->clock !== null ? ($this->clock)() : time();
    }

    private static function encode(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    private static function decode(string $text): string|false
    {
        return base64_decode(strtr($text, '-_', '+/'), true);
    }
}
