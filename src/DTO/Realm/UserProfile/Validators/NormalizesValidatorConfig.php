<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Validators;

use Assert\Assert;

/**
 * Shared reading, validation and encoding helpers for the typed validator DTOs.
 *
 * Keycloak stores validator configuration verbatim: a value written as the JSON number `3` is read
 * back as `3`, a value written as the string `"3"` is read back as `"3"`. The admin console sends
 * strings for numeric fields, while Keycloak's own built-in defaults are numbers. Typed DTOs
 * therefore keep the scalar exactly as given (`int|string`) and only convert in the getters, so
 * re-writing a user-profile document never rewrites someone else's representation.
 */
trait NormalizesValidatorConfig
{
    /**
     * A typed validator always knows its own type; the untyped fallback does not use this trait.
     */
    abstract public function getKnownType(): AttributeValidatorType;

    /**
     * @return array<string, mixed>
     */
    abstract public function getConfig(): array;

    #[\Override]
    public function getType(): string
    {
        return $this->getKnownType()->value;
    }

    /**
     * @return array{type: string, config: array<string, mixed>}
     */
    #[\Override]
    public function toArray(): array
    {
        return [
            'type' => $this->getType(),
            'config' => $this->getConfig(),
        ];
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function readIntegerish(array $config, string $key): int|string|null
    {
        if (!array_key_exists($key, $config) || $config[$key] === null) {
            return null;
        }

        /** @var mixed $value */
        $value = $config[$key];
        Assert::that($value)->integerish(sprintf('Validator config "%s" must be an integer.', $key));

        if (is_float($value)) {
            return (int) $value;
        }

        /** @var int|string $value */
        return $value;
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function readNumeric(array $config, string $key): int|float|string|null
    {
        if (!array_key_exists($key, $config) || $config[$key] === null) {
            return null;
        }

        /** @var mixed $value */
        $value = $config[$key];
        Assert::that($value)->numeric(sprintf('Validator config "%s" must be numeric.', $key));

        /** @var int|float|string $value */
        return $value;
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function readBoolean(array $config, string $key): bool|string|null
    {
        if (!array_key_exists($key, $config) || $config[$key] === null) {
            return null;
        }

        /** @var mixed $value */
        $value = $config[$key];
        if (is_bool($value)) {
            return $value;
        }

        Assert::that($value)->string(sprintf('Validator config "%s" must be a boolean.', $key));
        /** @var string $value */
        Assert::that(strtolower($value))->inArray(
            ['true', 'false'],
            sprintf('Validator config "%s" must be a boolean.', $key),
        );

        return $value;
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function readString(array $config, string $key): ?string
    {
        if (!array_key_exists($key, $config) || $config[$key] === null) {
            return null;
        }

        /** @var mixed $value */
        $value = $config[$key];
        Assert::that($value)->string(sprintf('Validator config "%s" must be a string.', $key));

        /** @var string $value */
        return $value;
    }

    /**
     * Keycloak's `MultivaluedString` config properties are JSON arrays of strings.
     *
     * @param array<string, mixed> $config
     * @return list<string>|null
     */
    private static function readStringList(array $config, string $key): ?array
    {
        if (!array_key_exists($key, $config) || $config[$key] === null) {
            return null;
        }

        /** @var mixed $raw */
        $raw = $config[$key];
        Assert::that($raw)->isArray(sprintf('Validator config "%s" must be a list of strings.', $key));

        /** @var array<array-key, mixed> $raw */
        $values = [];
        foreach ($raw as $value) {
            Assert::that($value)->string(sprintf('Validator config "%s" must be a list of strings.', $key));
            /** @var string $value */
            $values[] = $value;
        }

        return $values;
    }

    /**
     * Unknown configuration keys are kept so that options this library does not model yet
     * (or options added by a newer Keycloak) survive a read-modify-write cycle.
     *
     * @param array<string, mixed> $config
     * @param list<string> $knownKeys
     * @return array<string, mixed>
     */
    private static function readExtra(array $config, array $knownKeys): array
    {
        $extra = $config;
        foreach ($knownKeys as $key) {
            unset($extra[$key]);
        }

        return $extra;
    }

    /**
     * @param array<string, mixed> $extra
     * @param list<string> $knownKeys
     */
    private static function assertExtra(array $extra, array $knownKeys): void
    {
        foreach (array_keys($extra) as $key) {
            Assert::that($key)->string()->notBlank();
            Assert::that($key)->notInArray(
                $knownKeys,
                sprintf('Validator config "%s" is a typed option and must not be passed as extra.', (string) $key),
            );
        }
    }

    private static function assertOptionalText(?string $value, string $key): void
    {
        if ($value === null) {
            return;
        }

        Assert::that($value)->notBlank(sprintf('Validator config "%s" must not be blank.', $key));
    }

    /**
     * @param list<string>|null $values
     */
    private static function assertOptionalStringList(?array $values, string $key): void
    {
        if ($values === null) {
            return;
        }

        Assert::that($values)->notEmpty(sprintf('Validator config "%s" must not be empty.', $key));
        foreach ($values as $value) {
            Assert::that($value)->notBlank(sprintf('Validator config "%s" must not contain blank values.', $key));
        }
        Assert::that(array_values(array_unique($values)))->same(
            array_values($values),
            sprintf('Validator config "%s" must not contain duplicates.', $key),
        );
    }

    private static function assertIntegerish(int|string|null $value, string $key): void
    {
        if ($value === null) {
            return;
        }

        Assert::that($value)->integerish(sprintf('Validator config "%s" must be an integer.', $key));
    }

    private static function assertNumeric(int|float|string|null $value, string $key): void
    {
        if ($value === null) {
            return;
        }

        Assert::that($value)->numeric(sprintf('Validator config "%s" must be numeric.', $key));
    }

    private static function assertNotNegative(int|string|null $value, string $key): void
    {
        if ($value === null) {
            return;
        }

        Assert::that((int) $value)->greaterOrEqualThan(
            0,
            sprintf('Validator config "%s" must not be negative.', $key),
        );
    }

    private static function assertRange(int|float|string|null $min, int|float|string|null $max): void
    {
        if ($min === null || $max === null) {
            return;
        }

        Assert::that((float) $min)->lessOrEqualThan(
            (float) $max,
            'Validator config "min" must not be greater than "max".',
        );
    }

    private static function toInt(int|string|null $value): ?int
    {
        return $value === null ? null : (int) $value;
    }

    private static function toFloat(int|float|string|null $value): ?float
    {
        return $value === null ? null : (float) $value;
    }

    private static function toBool(bool|string|null $value): ?bool
    {
        if ($value === null) {
            return null;
        }

        return is_bool($value) ? $value : strtolower($value) === 'true';
    }

    /**
     * Emits the typed options in a stable order, dropping the unset ones, and appends unknown keys.
     *
     * @param array<string, mixed> $known
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private static function encodeConfig(array $known, array $extra): array
    {
        $config = [];
        foreach ($known as $key => $value) {
            if ($value === null) {
                continue;
            }

            $config[$key] = $value;
        }

        return array_merge($config, $extra);
    }
}
