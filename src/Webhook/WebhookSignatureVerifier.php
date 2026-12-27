<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Webhook;

use Apacheborys\KeycloakPhpClient\Clock\SystemClock;
use InvalidArgumentException;
use Psr\Clock\ClockInterface;

/**
 * Checks the X-Keycloak-Signature header of keycloak-event-delivery's http transport:
 * "t=<unix seconds>,v1=<lowercase hex HMAC-SHA256(secret, t + "." + body)>".
 *
 * Several secrets may be given (current and previous) so a secret can be rotated without refusing events.
 * Unknown keys in the header are ignored, and any v1 entry may match, so a sender can add a scheme later.
 */
final readonly class WebhookSignatureVerifier
{
    public const string HEADER = 'X-Keycloak-Signature';
    public const int DEFAULT_TOLERANCE_SECONDS = 300;

    private const int MAX_HEADER_LENGTH = 1024;

    private ClockInterface $clock;

    public function __construct(
        ?ClockInterface $clock = null,
        private int $toleranceSeconds = self::DEFAULT_TOLERANCE_SECONDS,
    ) {
        if ($toleranceSeconds < 1) {
            throw new InvalidArgumentException('The replay window must be at least one second.');
        }

        $this->clock = $clock ?? new SystemClock();
    }

    /**
     * @param string|list<string> $secrets the secret, or the secrets to accept during a rotation
     *
     * @throws WebhookSignatureException when the request must be refused
     */
    public function verify(string $body, ?string $signatureHeader, string|array $secrets): void
    {
        $secrets = is_string($secrets) ? [$secrets] : $secrets;
        if ($secrets === []) {
            throw new InvalidArgumentException('At least one webhook secret is required.');
        }

        foreach ($secrets as $secret) {
            if ($secret === '') {
                throw new InvalidArgumentException('A webhook secret must not be empty.');
            }
        }

        [$timestamp, $signatures] = $this->parse($signatureHeader);

        $now = $this->clock->now()->getTimestamp();
        if ($timestamp < $now - $this->toleranceSeconds) {
            throw new WebhookSignatureException(WebhookSignatureFailure::Expired);
        }

        if ($timestamp > $now + $this->toleranceSeconds) {
            throw new WebhookSignatureException(WebhookSignatureFailure::FromTheFuture);
        }

        $signed = $timestamp . '.' . $body;
        foreach ($secrets as $secret) {
            $expected = hash_hmac('sha256', $signed, $secret);
            foreach ($signatures as $signature) {
                if (hash_equals($expected, $signature)) {
                    return;
                }
            }
        }

        throw new WebhookSignatureException(WebhookSignatureFailure::Mismatch);
    }

    /**
     * @return array{int, non-empty-list<string>}
     */
    private function parse(?string $header): array
    {
        if ($header === null || $header === '' || strlen($header) > self::MAX_HEADER_LENGTH) {
            throw new WebhookSignatureException(WebhookSignatureFailure::Malformed);
        }

        $timestamp = null;
        $signatures = [];
        foreach (explode(',', $header) as $part) {
            $pair = explode('=', trim($part, ' '), 2);
            if (count($pair) !== 2) {
                throw new WebhookSignatureException(WebhookSignatureFailure::Malformed);
            }

            [$key, $value] = $pair;
            if ($key === 't') {
                if ($timestamp !== null || preg_match('/^[0-9]{1,12}$/D', $value) !== 1) {
                    throw new WebhookSignatureException(WebhookSignatureFailure::Malformed);
                }

                $timestamp = (int) $value;
            } elseif ($key === 'v1') {
                if (preg_match('/^[0-9a-f]{64}$/D', $value) !== 1) {
                    throw new WebhookSignatureException(WebhookSignatureFailure::Malformed);
                }

                $signatures[] = $value;
            }
        }

        if ($timestamp === null || $signatures === []) {
            throw new WebhookSignatureException(WebhookSignatureFailure::Malformed);
        }

        return [$timestamp, $signatures];
    }
}
