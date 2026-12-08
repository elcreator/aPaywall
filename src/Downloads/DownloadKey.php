<?php

namespace Elcreator\aPaywall\Downloads;

use Illuminate\Database\ConnectionInterface;

/**
 * The key that signs download links: `downloads.key` (32 bytes, base64 or hex), else a random key
 * generated once and kept in the database. A configured key that cannot be read stops every link
 * rather than falling back to another key.
 */
final class DownloadKey
{
    public const TABLE = 'paywall_secrets';
    public const NAME = 'download_links';

    private ?string $key = null;

    public function __construct(private readonly ConnectionInterface $db, private readonly string $configured = '')
    {
    }

    /** @throws \RuntimeException when the configured key is malformed or none can be stored */
    public function bytes(): string
    {
        return $this->key ??= trim($this->configured) !== '' ? self::decode($this->configured) : $this->stored();
    }

    public static function decode(string $encoded): string
    {
        $encoded = trim($encoded);

        if (preg_match('/^[0-9a-f]{64}$/iD', $encoded)) {
            return (string) hex2bin($encoded);
        }

        $raw = base64_decode(str_starts_with($encoded, 'base64:') ? substr($encoded, 7) : $encoded, true);

        if ($raw === false || strlen($raw) !== 32) {
            throw new \RuntimeException('aPaywall: downloads.key must be 32 random bytes as base64 or 64 hex characters.');
        }

        return $raw;
    }

    private function stored(): string
    {
        $read = fn (): ?string => ($value = $this->db->table(self::TABLE)->where('name', self::NAME)->value('value')) === null ? null : (string) $value;

        if (($value = $read()) === null) {
            // Two first requests may race: the primary key keeps the first key, both read it back.
            $this->db->table(self::TABLE)->insertOrIgnore([
                'name' => self::NAME,
                'value' => bin2hex(random_bytes(32)),
                'created_at' => date('Y-m-d H:i:s'),
            ]);
            $value = $read() ?? throw new \RuntimeException('aPaywall: the download link key could not be stored.');
        }

        return self::decode($value);
    }
}
