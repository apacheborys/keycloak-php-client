<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Service\Internal;

/**
 * SubjectPublicKeyInfo PEM from an RSA modulus and exponent (RFC 7518 §6.3.1), in the minimal DER encoding that
 * OpenSSL itself exports, so that JWKs without `x5c` verify too.
 *
 * @internal
 */
final class RsaPublicKeyPem
{
    /**
     * @param string $modulus  big-endian bytes, leading zero bytes allowed
     * @param string $exponent big-endian bytes, leading zero bytes allowed
     */
    public static function fromModulusAndExponent(string $modulus, string $exponent): string
    {
        $rsaPublicKey = self::sequence(self::unsignedInteger($modulus) . self::unsignedInteger($exponent));
        // AlgorithmIdentifier { rsaEncryption, NULL }
        $algorithmIdentifier = "\x30\x0d\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01\x05\x00";
        $bitString = "\x03" . self::length(strlen($rsaPublicKey) + 1) . "\x00" . $rsaPublicKey;

        return "-----BEGIN PUBLIC KEY-----\n"
            . chunk_split(base64_encode(self::sequence($algorithmIdentifier . $bitString)), 64, "\n")
            . "-----END PUBLIC KEY-----\n";
    }

    private static function sequence(string $content): string
    {
        return "\x30" . self::length(strlen($content)) . $content;
    }

    private static function unsignedInteger(string $bytes): string
    {
        $bytes = ltrim($bytes, "\x00");
        if ($bytes === '' || ord($bytes[0]) > 0x7f) {
            $bytes = "\x00" . $bytes;
        }

        return "\x02" . self::length(strlen($bytes)) . $bytes;
    }

    private static function length(int $length): string
    {
        if ($length < 0x80) {
            return pack('C', $length);
        }

        $encoded = ltrim(pack('N', $length), "\x00");

        return pack('C', 0x80 | strlen($encoded)) . $encoded;
    }
}
