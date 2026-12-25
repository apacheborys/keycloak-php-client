<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Tests\Service\Internal;

use Apacheborys\KeycloakPhpClient\Service\Internal\RsaPublicKeyPem;
use Apacheborys\KeycloakPhpClient\Tests\Support\JwtTestFactory;
use OpenSSLAsymmetricKey;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RsaPublicKeyPemTest extends TestCase
{
    /**
     * @return iterable<string, array{int}>
     */
    public static function keySizes(): iterable
    {
        // 512 bits: the RSAPublicKey sequence is under 128 bytes (short-form DER lengths);
        // 4096 bits: two-byte long-form lengths.
        foreach ([512, 1024, 2048, 3072, 4096] as $bits) {
            yield $bits . ' bits' => [$bits];
        }
    }

    #[DataProvider('keySizes')]
    public function testMatchesTheKeyOpenSslExports(int $bits): void
    {
        [$modulus, $exponent, $expected] = self::generate($bits);

        self::assertSame($expected, RsaPublicKeyPem::fromModulusAndExponent($modulus, $exponent));
    }

    public function testIgnoresLeadingZeroBytes(): void
    {
        [$modulus, $exponent, $expected] = self::generate(1024);

        self::assertSame($expected, RsaPublicKeyPem::fromModulusAndExponent("\x00\x00" . $modulus, "\x00" . $exponent));
    }

    public function testPadsAnIntegerOnlyWhenItsHighBitIsSet(): void
    {
        [$modulus] = self::generate(512);

        $der7f = self::der(RsaPublicKeyPem::fromModulusAndExponent($modulus, "\x7f\x01"));
        self::assertStringContainsString("\x02\x02\x7f\x01", $der7f);
        self::assertStringNotContainsString("\x02\x03\x00\x7f\x01", $der7f);

        $der80 = self::der(RsaPublicKeyPem::fromModulusAndExponent($modulus, "\x80\x01"));
        self::assertStringContainsString("\x02\x03\x00\x80\x01", $der80);
    }

    public function testUsesTheLongFormForALengthOfExactly128(): void
    {
        // 127 bytes with the high bit set become a 128-byte INTEGER: its length needs the long form 0x81 0x80.
        $der = self::der(RsaPublicKeyPem::fromModulusAndExponent(str_repeat("\xff", 127), "\x01\x00\x01"));

        self::assertStringContainsString("\x02\x81\x80\x00\xff", $der);
    }

    /**
     * @return array{string, string, string}
     */
    private static function generate(int $bits): array
    {
        $key = openssl_pkey_new(['private_key_bits' => $bits, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        self::assertInstanceOf(OpenSSLAsymmetricKey::class, $key);
        [$modulus, $exponent] = JwtTestFactory::rsaModulusAndExponent($key);
        $details = openssl_pkey_get_details($key);
        self::assertIsArray($details);
        self::assertIsString($details['key'] ?? null);

        return [$modulus, $exponent, $details['key']];
    }

    private static function der(string $pem): string
    {
        $body = preg_replace('/-----[A-Z ]+-----|\s+/', '', $pem);
        self::assertIsString($body);

        return (string) base64_decode($body, true);
    }
}
