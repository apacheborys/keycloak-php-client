<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Service;

use Apacheborys\KeycloakPhpClient\DTO\Response\Oidc\JwkDto;
use Apacheborys\KeycloakPhpClient\Entity\JsonWebToken;
use Apacheborys\KeycloakPhpClient\Http\KeycloakHttpClientInterface;
use Override;
use Psr\Log\LoggerInterface;

final readonly class KeycloakJwtVerificationService implements KeycloakJwtVerificationServiceInterface
{
    public function __construct(
        private KeycloakHttpClientInterface $httpClient,
        private ?LoggerInterface $logger = null,
    ) {
    }

    #[Override]
    public function verifyJwt(string $jwt): bool
    {
        $jwtFingerprint = sha1(string: $jwt);

        try {
            $token = JsonWebToken::fromRawToken(rawToken: $jwt);
        } catch (\Throwable $exception) {
            $this->debug(
                message: 'JWT verification failed: unable to parse token.',
                context: [
                    'jwt_fingerprint' => $jwtFingerprint,
                    'exception_message' => $exception->getMessage(),
                ],
            );

            return false;
        }

        $temporalFailureReason = null;
        if (!$this->verifyTemporalClaims(token: $token, failureReason: $temporalFailureReason)) {
            $this->debug(
                message: 'JWT verification failed: temporal claims check failed.',
                context: [
                    'jwt_fingerprint' => $jwtFingerprint,
                    'reason' => $temporalFailureReason,
                    'exp' => $token->getPayload()->getExp()->getTimestamp(),
                    'iat' => $token->getPayload()->getIat()->getTimestamp(),
                ],
            );

            return false;
        }

        // Checked before any lookup: `none`, HMAC or unknown algorithms never cost a network call.
        $opensslAlgorithm = $this->resolveOpenSslAlgorithm(algorithm: $token->getHeader()->getAlg());
        if ($opensslAlgorithm === null) {
            $this->debug(
                message: 'JWT verification failed: unsupported signing algorithm.',
                context: [
                    'jwt_fingerprint' => $jwtFingerprint,
                    'alg' => $token->getHeader()->getAlg(),
                ],
            );

            return false;
        }

        $realm = $this->extractRealmFromIssuer(issuer: $token->getPayload()->getIss());
        if ($realm === null) {
            $this->debug(
                message: 'JWT verification failed: realm cannot be extracted from token issuer.',
                context: [
                    'jwt_fingerprint' => $jwtFingerprint,
                    'issuer' => $token->getPayload()->getIss(),
                ],
            );

            return false;
        }

        try {
            $openIdConfiguration = $this->httpClient->getOpenIdConfiguration(realm: $realm);

            if ($openIdConfiguration->getIssuer() !== $token->getPayload()->getIss()) {
                $this->debug('JWT verification failed: discovery issuer does not match token issuer.', [
                    'jwt_fingerprint' => $jwtFingerprint,
                    'reason' => 'discovery_issuer_mismatch',
                ]);

                return false;
            }

            $jwk = $this->httpClient->findSigningKey(
                realm: $realm,
                kid: $token->getHeader()->getKid(),
                alg: $token->getHeader()->getAlg(),
            );
        } catch (\Throwable $exception) {
            $this->debug(
                message: 'JWT verification failed: unable to obtain OpenID configuration or signing key.',
                context: [
                    'jwt_fingerprint' => $jwtFingerprint,
                    'realm' => $realm,
                    'kid' => $token->getHeader()->getKid(),
                    'exception_message' => $exception->getMessage(),
                ],
            );

            return false;
        }

        if (!$jwk instanceof JwkDto) {
            $this->debug(
                message: 'JWT verification failed: no signing key for token kid and alg.',
                context: [
                    'jwt_fingerprint' => $jwtFingerprint,
                    'realm' => $realm,
                    'kid' => $token->getHeader()->getKid(),
                ],
            );

            return false;
        }

        if (
            !$this->verifySignatureWithJwk(
                jwt: $jwt,
                opensslAlgorithm: $opensslAlgorithm,
                jwk: $jwk
            )
        ) {
            $this->debug(
                message: 'JWT verification failed: signature verification returned false.',
                context: [
                    'jwt_fingerprint' => $jwtFingerprint,
                    'realm' => $realm,
                    'kid' => $token->getHeader()->getKid(),
                    'alg' => $token->getHeader()->getAlg(),
                ],
            );

            return false;
        }

        $this->debug(
            message: 'JWT verification succeeded.',
            context: [
                'jwt_fingerprint' => $jwtFingerprint,
                'realm' => $realm,
                'kid' => $token->getHeader()->getKid(),
            ],
        );

        return true;
    }

    private function verifyTemporalClaims(JsonWebToken $token, ?string &$failureReason = null): bool
    {
        $now = time();

        if ($token->getPayload()->getExp()->getTimestamp() <= $now) {
            $failureReason = 'token_expired';
            return false;
        }

        if ($token->getPayload()->getIat()->getTimestamp() > ($now + 300)) {
            $failureReason = 'token_issued_in_future';
            return false;
        }

        return true;
    }

    private function extractRealmFromIssuer(string $issuer): ?string
    {
        $path = parse_url(url: $issuer, component: PHP_URL_PATH);
        if (!is_string(value: $path) || $path === '') {
            return null;
        }

        $segments = explode(separator: '/', string: trim(string: $path, characters: '/'));

        foreach ($segments as $index => $segment) {
            if ($segment !== 'realms') {
                continue;
            }

            $realm = $segments[$index + 1] ?? null;
            if (!is_string($realm) || $realm === '') {
                return null;
            }

            return $realm;
        }

        return null;
    }

    private function verifySignatureWithJwk(string $jwt, int $opensslAlgorithm, JwkDto $jwk): bool
    {
        $pem = $this->buildPublicKeyPem(jwk: $jwk);
        if ($pem === null) {
            return false;
        }

        $publicKey = openssl_pkey_get_public(public_key: $pem);

        if ($publicKey === false) {
            return false;
        }

        $parts = explode(separator: '.', string: $jwt);
        if (count(value: $parts) !== 3) {
            return false;
        }

        $signature = $this->decodeBase64Url(value: $parts[2]);
        if ($signature === null) {
            return false;
        }

        $input = $parts[0] . '.' . $parts[1];
        $result = openssl_verify(
            data: $input,
            signature: $signature,
            public_key: $publicKey,
            algorithm: $opensslAlgorithm
        );

        return $result === 1;
    }

    private function resolveOpenSslAlgorithm(string $algorithm): ?int
    {
        return match ($algorithm) {
            'RS256' => OPENSSL_ALGO_SHA256,
            'RS384' => OPENSSL_ALGO_SHA384,
            'RS512' => OPENSSL_ALGO_SHA512,
            default => null,
        };
    }

    /**
     * SubjectPublicKeyInfo PEM from the RSA modulus and exponent (RFC 7518 §6.3.1), so keys without
     * `x5c` verify too.
     */
    private function buildPublicKeyPem(JwkDto $jwk): ?string
    {
        $modulus = $this->decodeBase64Url(value: $jwk->getN());
        $exponent = $this->decodeBase64Url(value: $jwk->getE());
        if ($modulus === null || $exponent === null || $modulus === '' || $exponent === '') {
            return null;
        }

        $rsaPublicKey = $this->derSequence(
            content: $this->derUnsignedInteger(bytes: $modulus) . $this->derUnsignedInteger(bytes: $exponent),
        );
        // AlgorithmIdentifier { rsaEncryption, NULL }
        $algorithmIdentifier = (string) hex2bin(string: '300d06092a864886f70d0101010500');
        $bitString = "\x03" . $this->derLength(length: strlen(string: $rsaPublicKey) + 1) . "\x00" . $rsaPublicKey;
        $subjectPublicKeyInfo = $this->derSequence(content: $algorithmIdentifier . $bitString);

        return "-----BEGIN PUBLIC KEY-----\n"
            . chunk_split(string: base64_encode(string: $subjectPublicKeyInfo), length: 64, separator: "\n")
            . "-----END PUBLIC KEY-----\n";
    }

    private function derSequence(string $content): string
    {
        return "\x30" . $this->derLength(length: strlen(string: $content)) . $content;
    }

    private function derUnsignedInteger(string $bytes): string
    {
        $bytes = ltrim(string: $bytes, characters: "\x00");
        if ($bytes === '' || ord(character: $bytes[0]) > 0x7f) {
            $bytes = "\x00" . $bytes;
        }

        return "\x02" . $this->derLength(length: strlen(string: $bytes)) . $bytes;
    }

    private function derLength(int $length): string
    {
        if ($length < 0x80) {
            return chr(codepoint: $length);
        }

        $encoded = ltrim(string: pack('N', $length), characters: "\x00");

        return chr(codepoint: 0x80 | strlen(string: $encoded)) . $encoded;
    }

    private function decodeBase64Url(string $value): ?string
    {
        $remainder = strlen(string: $value) % 4;
        if ($remainder !== 0) {
            $value .= str_repeat(string: '=', times: 4 - $remainder);
        }

        $decoded = base64_decode(string: strtr(string: $value, from: '-_', to: '+/'), strict: true);
        if ($decoded === false) {
            return null;
        }

        return $decoded;
    }

    /**
     * @param array<string, mixed> $context
     */
    private function debug(string $message, array $context = []): void
    {
        $this->logger?->debug(message: $message, context: $context);
    }
}
