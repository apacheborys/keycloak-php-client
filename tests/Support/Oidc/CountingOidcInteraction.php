<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Tests\Support\Oidc;

use Apacheborys\KeycloakPhpClient\DTO\Request\Oidc\OidcTokenRequestDto;
use Apacheborys\KeycloakPhpClient\DTO\Response\Oidc\JwksDto;
use Apacheborys\KeycloakPhpClient\DTO\Response\Oidc\OidcTokenResponseDto;
use Apacheborys\KeycloakPhpClient\DTO\Response\Oidc\OpenIdConfigurationDto;
use Apacheborys\KeycloakPhpClient\Http\OidcInteractionHttpClientInterface;
use LogicException;
use Throwable;

/**
 * Uncached OIDC layer for cache tests: answers from per-method queues (the last answer repeats)
 * and counts calls, so a test can assert exactly how often Keycloak would have been asked.
 */
final class CountingOidcInteraction implements OidcInteractionHttpClientInterface
{
    /** @var list<OpenIdConfigurationDto|Throwable> */
    private array $discovery = [];
    /** @var list<JwksDto|Throwable> */
    private array $jwks = [];
    /** @var list<string> */
    public array $requestedJwksUris = [];
    public int $discoveryCalls = 0;

    public function answerDiscovery(OpenIdConfigurationDto|Throwable ...$answers): void
    {
        $this->discovery = array_values($answers);
    }

    public function answerJwks(JwksDto|Throwable ...$answers): void
    {
        $this->jwks = array_values($answers);
    }

    public function jwksCalls(): int
    {
        return count($this->requestedJwksUris);
    }

    public function getOpenIdConfiguration(string $realm): OpenIdConfigurationDto
    {
        $this->discoveryCalls++;

        return self::next($this->discovery);
    }

    public function getJwks(string $jwksUri): JwksDto
    {
        $this->requestedJwksUris[] = $jwksUri;

        return self::next($this->jwks);
    }

    public function getAvailableRealms(): array
    {
        throw new LogicException('Not used by the signing-key cache.');
    }

    public function requestToken(OidcTokenRequestDto $dto): OidcTokenResponseDto
    {
        throw new LogicException('Not used by the signing-key cache.');
    }

    /**
     * @template T of object
     * @param list<T|Throwable> $queue
     * @return T
     */
    private static function next(array &$queue): object
    {
        if ($queue === []) {
            throw new LogicException('No answer queued.');
        }

        $answer = count($queue) > 1 ? array_shift($queue) : $queue[0];
        if ($answer instanceof Throwable) {
            throw $answer;
        }

        return $answer;
    }
}
