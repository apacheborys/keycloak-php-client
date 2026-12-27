<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Tests\Webhook;

use Apacheborys\KeycloakPhpClient\Tests\Support\Clock\MutableClock;
use Apacheborys\KeycloakPhpClient\Webhook\WebhookSignatureException;
use Apacheborys\KeycloakPhpClient\Webhook\WebhookSignatureFailure;
use Apacheborys\KeycloakPhpClient\Webhook\WebhookSignatureVerifier;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WebhookSignatureVerifierTest extends TestCase
{
    private const string SECRET = 'whsec-0123456789abcdef';
    private const int NOW = 1_767_225_600;

    /**
     * @return iterable<string, array{string, int, string, string}>
     */
    public static function sharedVectors(): iterable
    {
        $file = json_decode(
            (string) file_get_contents(__DIR__ . '/../Fixtures/events/signature-vectors.json'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        self::assertIsArray($file);
        self::assertIsArray($file['vectors']);
        foreach ($file['vectors'] as $vector) {
            self::assertIsArray($vector);
            self::assertIsString($vector['name']);
            self::assertIsString($vector['secret']);
            self::assertIsInt($vector['timestamp']);
            self::assertIsString($vector['body']);
            self::assertIsString($vector['header']);
            yield $vector['name'] => [$vector['secret'], $vector['timestamp'], $vector['body'], $vector['header']];
        }
    }

    #[DataProvider('sharedVectors')]
    public function testAcceptsTheVectorsSharedWithTheJavaTransport(
        string $secret,
        int $timestamp,
        string $body,
        string $header,
    ): void {
        $this->verifier($timestamp)->verify($body, $header, $secret);
        $this->addToAssertionCount(1);
    }

    #[DataProvider('sharedVectors')]
    public function testRefusesAVectorWithOneByteOfTheBodyChanged(
        string $secret,
        int $timestamp,
        string $body,
        string $header,
    ): void {
        $this->expectFailure(WebhookSignatureFailure::Mismatch);
        $this->verifier($timestamp)->verify($body . ' ', $header, $secret);
    }

    public function testRefusesTheWrongSecret(): void
    {
        $this->expectFailure(WebhookSignatureFailure::Mismatch);
        $this->verifier()->verify('{}', self::header('{}'), 'another-secret-0123456789');
    }

    public function testAcceptsThePreviousSecretDuringARotation(): void
    {
        $this->verifier()->verify('{}', self::header('{}'), ['new-secret-0123456789', self::SECRET]);
        $this->addToAssertionCount(1);
    }

    public function testAcceptsAnyMatchingV1EntryAndIgnoresUnknownKeys(): void
    {
        $good = substr(self::header('{}'), strlen('t=' . self::NOW . ',v1='));
        $header = sprintf('t=%d, v0=a=b, v1=%s, v1=%s', self::NOW, str_repeat('0', 64), $good);

        $this->verifier()->verify('{}', $header, self::SECRET);
        $this->addToAssertionCount(1);
    }

    public function testAcceptsTimestampsAtTheEdgesOfTheWindow(): void
    {
        $this->verifier(self::NOW + 300)->verify('{}', self::header('{}'), self::SECRET);
        $this->verifier(self::NOW - 300)->verify('{}', self::header('{}'), self::SECRET);
        $this->addToAssertionCount(2);
    }

    public function testRefusesAnExpiredTimestamp(): void
    {
        $this->expectFailure(WebhookSignatureFailure::Expired);
        $this->verifier(self::NOW + 301)->verify('{}', self::header('{}'), self::SECRET);
    }

    public function testRefusesATimestampFromTheFuture(): void
    {
        $this->expectFailure(WebhookSignatureFailure::FromTheFuture);
        $this->verifier(self::NOW - 301)->verify('{}', self::header('{}'), self::SECRET);
    }

    public function testUsesTheConfiguredWindow(): void
    {
        $verifier = new WebhookSignatureVerifier(new MutableClock(new DateTimeImmutable('@' . (self::NOW + 61))), 60);

        $this->expectFailure(WebhookSignatureFailure::Expired);
        $verifier->verify('{}', self::header('{}'), self::SECRET);
    }

    public function testChecksTheTimeBeforeTheSignature(): void
    {
        $this->expectFailure(WebhookSignatureFailure::Expired);
        $this->verifier(self::NOW + 301)->verify('tampered', self::header('{}'), self::SECRET);
    }

    /**
     * @return iterable<string, array{string|null}>
     */
    public static function malformedHeaders(): iterable
    {
        $v1 = str_repeat('a', 64);
        yield 'missing' => [null];
        yield 'empty' => [''];
        yield 'too long' => ['t=' . self::NOW . ',v1=' . $v1 . ',x=' . str_repeat('y', 1024)];
        yield 'no timestamp' => ['v1=' . $v1];
        yield 'no signature' => ['t=' . self::NOW];
        yield 'a part without =' => ['t=' . self::NOW . ',v1=' . $v1 . ',junk'];
        yield 'timestamp not a number' => ['t=12a,v1=' . $v1];
        yield 'negative timestamp' => ['t=-5,v1=' . $v1];
        yield 'timestamp too long' => ['t=1234567890123,v1=' . $v1];
        yield 'two timestamps' => ['t=' . self::NOW . ',t=' . self::NOW . ',v1=' . $v1];
        yield 'uppercase hex' => ['t=' . self::NOW . ',v1=' . strtoupper($v1)];
        yield 'short hex' => ['t=' . self::NOW . ',v1=' . substr($v1, 1)];
        yield 'junk before the hex' => ['t=' . self::NOW . ',v1=g' . $v1];
        yield 'hex with a newline' => ['t=' . self::NOW . ',v1=' . $v1 . "\n"];
        yield 'timestamp with a newline' => ['t=' . self::NOW . "\n,v1=" . $v1];
        yield 'spaces around the equals sign' => ['t = ' . self::NOW . ',v1=' . $v1];
    }

    #[DataProvider('malformedHeaders')]
    public function testRefusesMalformedHeaders(?string $header): void
    {
        $this->expectFailure(WebhookSignatureFailure::Malformed);
        $this->verifier()->verify('{}', $header, self::SECRET);
    }

    public function testAcceptsAHeaderOfExactlyTheMaximumLength(): void
    {
        $header = self::header('{}');
        $header .= ',x=' . str_repeat('y', 1024 - strlen($header) - 3);
        self::assertSame(1024, strlen($header));

        $this->verifier()->verify('{}', $header, self::SECRET);
        $this->addToAssertionCount(1);
    }

    public function testRequiresASecret(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->verifier()->verify('{}', self::header('{}'), []);
    }

    public function testRefusesAnEmptySecretEvenNextToAGoodOne(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->verifier()->verify('{}', self::header('{}'), [self::SECRET, '']);
    }

    public function testRequiresAWindowOfAtLeastOneSecond(): void
    {
        new WebhookSignatureVerifier(null, 1);

        $this->expectException(InvalidArgumentException::class);
        new WebhookSignatureVerifier(null, 0);
    }

    public function testUsesTheSystemClockByDefault(): void
    {
        $body = '{"a":1}';
        $header = sprintf('t=%d,v1=%s', time(), hash_hmac('sha256', time() . '.' . $body, self::SECRET));

        new WebhookSignatureVerifier()->verify($body, $header, self::SECRET);
        $this->addToAssertionCount(1);
    }

    public function testTheMessageNamesTheReasonOnly(): void
    {
        try {
            $this->verifier()->verify('{"email":"ann@example.test"}', self::header('{}'), self::SECRET);
            self::fail('expected a refusal');
        } catch (WebhookSignatureException $exception) {
            self::assertSame('Webhook signature refused: mismatch', $exception->getMessage());
            self::assertSame(WebhookSignatureFailure::Mismatch, $exception->getReason());
        }
    }

    private function verifier(int $now = self::NOW): WebhookSignatureVerifier
    {
        return new WebhookSignatureVerifier(new MutableClock(new DateTimeImmutable('@' . $now)));
    }

    private static function header(string $body, int $timestamp = self::NOW): string
    {
        return sprintf('t=%d,v1=%s', $timestamp, hash_hmac('sha256', $timestamp . '.' . $body, self::SECRET));
    }

    private function expectFailure(WebhookSignatureFailure $reason): void
    {
        $this->expectException(WebhookSignatureException::class);
        $this->expectExceptionMessageIsOrContains('Webhook signature refused: ' . $reason->value);
    }
}
