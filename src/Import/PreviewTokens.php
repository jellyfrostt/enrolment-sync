<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use DateTimeImmutable;
use EnrolmentSync\Clock\Clock;
use EnrolmentSync\Exception\ConfigurationException;
use EnrolmentSync\Exception\ExpiredPreviewException;
use EnrolmentSync\Exception\InvalidPreviewTokenException;
use EnrolmentSync\Exception\OutdatedPreviewException;

/**
 * Signed proof that someone previewed this exact file against this exact database state,
 * through this interface (ARCHITECTURE §6.1):
 *
 *     base64url(json{sha256, revision, exp, aud}) . "." . base64url(HMAC-SHA256(secret, payload))
 *
 * aud is the Origin that issued the token: an HTTP API preview cannot be applied through the MCP
 * server or the other way round, since each must show its own preview first.
 */
final class PreviewTokens
{
    public function __construct(
        private readonly ?string $secret,
        private readonly int $ttlSeconds,
        private readonly Clock $clock,
    ) {
    }

    /** Null when no APP_SECRET is configured (the CLI does not need tokens). */
    public function issue(string $sha256, int $revision, Origin $audience): ?PreviewToken
    {
        if ($this->secret === null) {
            return null;
        }
        $expiresAt = new DateTimeImmutable('@' . ($this->clock->now()->getTimestamp() + $this->ttlSeconds));
        $payload = self::base64UrlEncode((string) json_encode([
            'sha256' => $sha256,
            'revision' => $revision,
            'exp' => $expiresAt->getTimestamp(),
            'aud' => $audience->value,
        ]));

        return new PreviewToken($payload . '.' . $this->sign($payload), $expiresAt);
    }

    /**
     * @throws InvalidPreviewTokenException when the token was not issued by us, or not for this
     *     interface, or is malformed
     * @throws ExpiredPreviewException when its expiry has passed
     * @throws OutdatedPreviewException when the file or the database changed since the preview
     */
    public function verify(string $token, string $sha256, int $revision, Origin $audience): void
    {
        $secret = $this->secret
            ?? throw new ConfigurationException('APP_SECRET is not set, so preview tokens cannot be checked.');
        $parts = explode('.', $token);
        if (count($parts) !== 2 || !hash_equals(self::hmac($secret, $parts[0]), $parts[1])) {
            throw new InvalidPreviewTokenException('The preview token is not valid. Preview the file again.');
        }
        $claims = json_decode((string) self::base64UrlDecode($parts[0]), true);
        if (
            !is_array($claims) || !is_string($claims['sha256'] ?? null)
            || !is_int($claims['revision'] ?? null) || !is_int($claims['exp'] ?? null)
            || !is_string($claims['aud'] ?? null)
        ) {
            throw new InvalidPreviewTokenException('The preview token is not valid. Preview the file again.');
        }
        if ($claims['aud'] !== $audience->value) {
            $issuer = Origin::tryFrom($claims['aud']);
            throw new InvalidPreviewTokenException(sprintf(
                'This preview token was issued by %1$s, not by %2$s. Preview the file with %2$s and apply with'
                . ' the token it returns.',
                $issuer === null ? 'another interface' : $issuer->previewer(),
                $audience->previewer(),
            ));
        }

        if ($claims['exp'] < $this->clock->now()->getTimestamp()) {
            throw new ExpiredPreviewException('The preview has expired. Preview the file again.');
        }
        if (!hash_equals($claims['sha256'], $sha256)) {
            throw new OutdatedPreviewException('The file is not the one that was previewed. Preview it again.');
        }
        if ($claims['revision'] !== $revision) {
            throw new OutdatedPreviewException('The database has changed since the preview. Preview the file again.');
        }
    }

    private function sign(string $payload): string
    {
        return self::hmac((string) $this->secret, $payload);
    }

    private static function hmac(string $secret, string $payload): string
    {
        return self::base64UrlEncode(hash_hmac('sha256', $payload, $secret, true));
    }

    private static function base64UrlEncode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private static function base64UrlDecode(string $text): string|false
    {
        return base64_decode(strtr($text, '-_', '+/'), true);
    }
}
