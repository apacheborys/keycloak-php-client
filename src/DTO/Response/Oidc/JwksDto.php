<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\DTO\Response\Oidc;

use Assert\InvalidArgumentException;
use Assert\Assert;

final readonly class JwksDto
{
    /**
     * @param list<JwkDto> $keys
     */
    public function __construct(
        private array $keys,
    ) {
        foreach ($this->keys as $key) {
            Assert::that($key)->isInstanceOf(JwkDto::class);
        }
    }

    /**
     * @return list<JwkDto>
     */
    public function getKeys(): array
    {
        return $this->keys;
    }

    /**
     * The key that may verify a token with this `kid` and `alg` (ADR 0008 rule 5): RSA (guaranteed
     * by parsing), `use` absent or `sig`, `alg` absent or equal to the token's.
     */
    public function findSigningKey(string $kid, string $alg): ?JwkDto
    {
        foreach ($this->keys as $key) {
            if (
                $key->getKid() === $kid
                && in_array($key->getUse(), [null, 'sig'], true)
                && in_array($key->getAlg(), [null, $alg], true)
            ) {
                return $key;
            }
        }

        return null;
    }

    /**
     * @return array{keys: list<array{
     *     kty: string,
     *     kid: string,
     *     use?: string,
     *     alg?: string,
     *     n: string,
     *     e: string,
     *     x5c: list<string>
     * }>}
     */
    public function toArray(): array
    {
        return [
            'keys' => array_map(
                static fn (JwkDto $key): array => $key->toArray(),
                $this->keys,
            ),
        ];
    }

    /**
     * Keeps only usable RSA keys. Other entries (EC or symmetric keys, or RSA keys missing a field)
     * are skipped, so one such key does not make the whole realm's set unusable.
     *
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        Assert::that($data)->keyExists('keys');
        Assert::that($data['keys'])->isArray();

        /** @var array{keys: array<int, mixed>} $data */
        $keysData = $data['keys'];

        $keys = [];
        foreach ($keysData as $item) {
            if (!is_array($item) || ($item['kty'] ?? null) !== 'RSA') {
                continue;
            }

            try {
                /** @var array<string, mixed> $item */
                $keys[] = JwkDto::fromArray($item);
            } catch (InvalidArgumentException) {
                continue;
            }
        }

        return new self(keys: $keys);
    }
}
