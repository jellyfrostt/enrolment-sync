<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit\Import;

use DateTimeImmutable;
use EnrolmentSync\Exception\ConfigurationException;
use EnrolmentSync\Exception\ExpiredPreviewException;
use EnrolmentSync\Exception\InvalidPreviewTokenException;
use EnrolmentSync\Exception\OutdatedPreviewException;
use EnrolmentSync\Import\Origin;
use EnrolmentSync\Import\PreviewTokens;
use EnrolmentSync\Tests\Support\FrozenClock;
use PHPUnit\Framework\TestCase;

final class PreviewTokensTest extends TestCase
{
    private const string SHA = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private FrozenClock $clock;
    private PreviewTokens $tokens;

    protected function setUp(): void
    {
        $this->clock = new FrozenClock(new DateTimeImmutable('2026-12-14T10:00:00Z'));
        $this->tokens = new PreviewTokens('secret', 1800, $this->clock);
    }

    public function testIssuedTokenVerifiesForTheSameFileAndRevision(): void
    {
        $token = $this->tokens->issue(self::SHA, 7, Origin::Api);

        self::assertNotNull($token);
        self::assertSame('2026-12-14T10:30:00+00:00', $token->expiresAt->format(DATE_ATOM));
        $this->tokens->verify($token->value, self::SHA, 7, Origin::Api);
        $this->addToAssertionCount(1);
    }

    public function testExpiredTokenIsRefused(): void
    {
        $token = $this->issue();
        $this->clock->advance('+1801 seconds');

        $this->expectException(ExpiredPreviewException::class);
        $this->expectExceptionMessage('expired');

        $this->tokens->verify($token, self::SHA, 7, Origin::Api);
    }

    public function testTokenIsStillValidAtItsExpirySecond(): void
    {
        $token = $this->issue();
        $this->clock->advance('+1800 seconds');

        $this->tokens->verify($token, self::SHA, 7, Origin::Api);
        $this->addToAssertionCount(1);
    }

    public function testOtherFileIsRefused(): void
    {
        $this->expectException(OutdatedPreviewException::class);
        $this->expectExceptionMessage('not the one that was previewed');

        $this->tokens->verify($this->issue(), str_repeat('b', 64), 7, Origin::Api);
    }

    public function testChangedDatabaseIsRefused(): void
    {
        $this->expectException(OutdatedPreviewException::class);
        $this->expectExceptionMessage('database has changed');

        $this->tokens->verify($this->issue(), self::SHA, 8, Origin::Api);
    }

    public function testTamperedPayloadIsInvalid(): void
    {
        [$payload, $signature] = explode('.', $this->issue());
        $claims = (array) json_decode((string) base64_decode(strtr($payload, '-_', '+/')), true);
        $claims['revision'] = 8;
        $forged = rtrim(strtr(base64_encode((string) json_encode($claims)), '+/', '-_'), '=');

        $this->expectException(InvalidPreviewTokenException::class);

        $this->tokens->verify($forged . '.' . $signature, self::SHA, 8, Origin::Api);
    }

    public function testTokenSignedWithAnotherSecretIsInvalid(): void
    {
        $other = (new PreviewTokens('other-secret', 1800, $this->clock))->issue(self::SHA, 7, Origin::Api);
        self::assertNotNull($other);

        $this->expectException(InvalidPreviewTokenException::class);

        $this->tokens->verify($other->value, self::SHA, 7, Origin::Api);
    }

    public function testTokenIssuedForAnotherInterfaceIsInvalid(): void
    {
        $this->expectException(InvalidPreviewTokenException::class);
        $this->expectExceptionMessage(
            'This preview token was issued by the HTTP API, not by the MCP tool preview_import.',
        );

        $this->tokens->verify($this->issue(), self::SHA, 7, Origin::Mcp);
    }

    public function testSignedTokenWithoutAnAudienceIsInvalid(): void
    {
        // The shape tokens had before they named their interface.
        $payload = rtrim(strtr(base64_encode((string) json_encode([
            'sha256' => self::SHA,
            'revision' => 7,
            'exp' => 1_800_000_000,
        ])), '+/', '-_'), '=');
        $signature = rtrim(strtr(base64_encode(hash_hmac('sha256', $payload, 'secret', true)), '+/', '-_'), '=');

        $this->expectException(InvalidPreviewTokenException::class);
        $this->expectExceptionMessage('The preview token is not valid.');

        $this->tokens->verify($payload . '.' . $signature, self::SHA, 7, Origin::Api);
    }

    public function testGarbageIsInvalid(): void
    {
        $this->expectException(InvalidPreviewTokenException::class);

        $this->tokens->verify('not-a-token', self::SHA, 7, Origin::Api);
    }

    public function testWithoutSecretNoTokenIsIssuedAndVerifyIsAConfigurationError(): void
    {
        $tokens = new PreviewTokens(null, 1800, $this->clock);

        self::assertNull($tokens->issue(self::SHA, 7, Origin::Api));
        $this->expectException(ConfigurationException::class);
        $tokens->verify('x.y', self::SHA, 7, Origin::Api);
    }

    private function issue(): string
    {
        $token = $this->tokens->issue(self::SHA, 7, Origin::Api);
        self::assertNotNull($token);

        return $token->value;
    }
}
