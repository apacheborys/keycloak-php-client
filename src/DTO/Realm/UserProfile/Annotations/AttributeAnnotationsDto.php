<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Annotations;

use Assert\Assert;
use Assert\AssertionFailedException;

/**
 * The annotations of one user-profile attribute - the Admin Console's **Annotations** table.
 *
 * Keycloak stores them as a JSON object keyed by annotation name, so an attribute holds at most one
 * value per key. Values are not all strings: `inputOptionLabels` is an object, and numeric settings
 * arrive as numbers or as strings depending on who wrote them. Values are therefore kept exactly as
 * given and converted only in the typed getters, so re-saving a realm never rewrites a
 * representation somebody else chose.
 *
 * Reading and declaring differ on purpose, as they do for validators:
 *
 * - {@see self::fromKeycloakArray()} is lenient. Whatever Keycloak returns is kept, including a
 *   value that breaks the rules below, because reading a realm must never fail.
 * - {@see self::of()} and {@see self::with()} are strict. A misspelled input type or a non-numeric
 *   size is refused in the application, instead of being ignored by Keycloak at render time.
 *
 * Keycloak accepts any annotation key, so unknown keys are carried through untouched - which is also
 * the way to write a value this library does not know yet, through `fromKeycloakArray()`.
 */
final readonly class AttributeAnnotationsDto
{
    /**
     * @param array<string, mixed> $annotations
     */
    private function __construct(private array $annotations)
    {
    }

    /**
     * Declares annotations, validating the keys this library knows.
     *
     * Keys are plain strings, because PHP array keys cannot be enum cases; use
     * `AttributeAnnotation::INPUT_TYPE->value` where you want the constant, or {@see self::with()},
     * which takes the enum directly.
     *
     * @param array<string, mixed> $annotations
     * @throws AssertionFailedException
     */
    public static function of(array $annotations = []): self
    {
        $checked = [];
        foreach ($annotations as $name => $value) {
            Assert::that($name)->string()->notBlank('An annotation key must not be blank.');
            /** @var string $name */
            $checked[$name] = self::normalize($value);
            self::assertValue(name: $name, value: $checked[$name]);
        }

        return new self($checked);
    }

    /**
     * Keeps what Keycloak returned, including values the typed rules would refuse.
     *
     * @param array<string, mixed> $annotations
     */
    public static function fromKeycloakArray(array $annotations): self
    {
        $kept = [];
        foreach ($annotations as $key => $value) {
            Assert::that($key)->string()->notBlank();
            /** @var string $key */
            $kept[$key] = $value;
        }

        return new self($kept);
    }

    /**
     * @return array<string, mixed>
     */
    public function toKeycloakArray(): array
    {
        return $this->annotations;
    }

    public function isEmpty(): bool
    {
        return $this->annotations === [];
    }

    public function count(): int
    {
        return count($this->annotations);
    }

    public function has(AttributeAnnotation|string $annotation): bool
    {
        return array_key_exists(self::nameOf($annotation), $this->annotations);
    }

    public function get(AttributeAnnotation|string $annotation): mixed
    {
        return $this->annotations[self::nameOf($annotation)] ?? null;
    }

    /**
     * Sets the annotation, replacing an existing value of the same key. A backed enum - typically
     * {@see InputType} - may be passed as the value and is stored as its plain value.
     *
     * @throws AssertionFailedException
     */
    public function with(AttributeAnnotation|string $annotation, mixed $value): self
    {
        $name = self::nameOf($annotation);
        Assert::that($name)->notBlank('An annotation key must not be blank.');
        $value = self::normalize($value);
        self::assertValue(name: $name, value: $value);

        $annotations = $this->annotations;
        $annotations[$name] = $value;

        return new self($annotations);
    }

    /**
     * Removes the annotation; removing an absent key is a no-op.
     */
    public function without(AttributeAnnotation|string $annotation): self
    {
        $annotations = $this->annotations;
        unset($annotations[self::nameOf($annotation)]);

        return new self($annotations);
    }

    /**
     * Unknown keys, which Keycloak accepts and this library does not model.
     *
     * @return array<string, mixed>
     */
    public function getExtra(): array
    {
        $extra = $this->annotations;
        foreach (AttributeAnnotation::cases() as $case) {
            unset($extra[$case->value]);
        }

        return $extra;
    }

    /**
     * The form control, or null when unset or set to a value this library does not know.
     */
    public function getInputType(): ?InputType
    {
        $value = $this->get(AttributeAnnotation::INPUT_TYPE);

        return is_string($value) ? InputType::tryFrom($value) : null;
    }

    /**
     * The raw `inputType`, including a value {@see InputType} does not list.
     */
    public function getInputTypeValue(): ?string
    {
        return $this->stringAt(AttributeAnnotation::INPUT_TYPE);
    }

    /**
     * Option labels keyed by option value; entries that are not strings are skipped.
     *
     * @return array<string, string>
     */
    public function getOptionLabels(): array
    {
        $value = $this->get(AttributeAnnotation::INPUT_OPTION_LABELS);
        if (!is_array($value)) {
            return [];
        }

        $labels = [];
        /** @var mixed $label */
        foreach ($value as $option => $label) {
            if (is_string($label)) {
                $labels[(string) $option] = $label;
            }
        }

        return $labels;
    }

    public function getOptionLabelsI18nPrefix(): ?string
    {
        return $this->stringAt(AttributeAnnotation::INPUT_OPTION_LABELS_I18N_PREFIX);
    }

    public function getPlaceholder(): ?string
    {
        return $this->stringAt(AttributeAnnotation::INPUT_TYPE_PLACEHOLDER);
    }

    public function getHelperTextBefore(): ?string
    {
        return $this->stringAt(AttributeAnnotation::INPUT_HELPER_TEXT_BEFORE);
    }

    public function getHelperTextAfter(): ?string
    {
        return $this->stringAt(AttributeAnnotation::INPUT_HELPER_TEXT_AFTER);
    }

    public function getPattern(): ?string
    {
        return $this->stringAt(AttributeAnnotation::INPUT_TYPE_PATTERN);
    }

    public function getNumberFormat(): ?string
    {
        return $this->stringAt(AttributeAnnotation::KC_NUMBER_FORMAT);
    }

    public function getNumberUnFormat(): ?string
    {
        return $this->stringAt(AttributeAnnotation::KC_NUMBER_UNFORMAT);
    }

    public function getSize(): ?int
    {
        return $this->intAt(AttributeAnnotation::INPUT_TYPE_SIZE);
    }

    public function getCols(): ?int
    {
        return $this->intAt(AttributeAnnotation::INPUT_TYPE_COLS);
    }

    public function getRows(): ?int
    {
        return $this->intAt(AttributeAnnotation::INPUT_TYPE_ROWS);
    }

    public function getMaxLength(): ?int
    {
        return $this->intAt(AttributeAnnotation::INPUT_TYPE_MAXLENGTH);
    }

    public function getMinLength(): ?int
    {
        return $this->intAt(AttributeAnnotation::INPUT_TYPE_MINLENGTH);
    }

    public function getStep(): ?float
    {
        $value = $this->get(AttributeAnnotation::INPUT_TYPE_STEP);

        return is_int($value) || is_float($value) || (is_string($value) && is_numeric($value))
            ? (float) $value
            : null;
    }

    /**
     * Lower bound as written: a number for `html5-number`, a date for `html5-date`.
     */
    public function getMin(): ?string
    {
        return $this->scalarAt(AttributeAnnotation::INPUT_TYPE_MIN);
    }

    /**
     * Upper bound as written: a number for `html5-number`, a date for `html5-date`.
     */
    public function getMax(): ?string
    {
        return $this->scalarAt(AttributeAnnotation::INPUT_TYPE_MAX);
    }

    private function stringAt(AttributeAnnotation $annotation): ?string
    {
        $value = $this->get($annotation);

        return is_string($value) ? $value : null;
    }

    private function scalarAt(AttributeAnnotation $annotation): ?string
    {
        $value = $this->get($annotation);

        return is_string($value) || is_int($value) || is_float($value) ? (string) $value : null;
    }

    private function intAt(AttributeAnnotation $annotation): ?int
    {
        $value = $this->get($annotation);

        return is_int($value) || (is_string($value) && is_numeric($value)) ? (int) $value : null;
    }

    /**
     * Declaring with an enum - `InputType::SELECT` - is the same as declaring with its value, and
     * what is stored and sent is always the plain value Keycloak expects.
     */
    private static function normalize(mixed $value): mixed
    {
        return $value instanceof \BackedEnum ? $value->value : $value;
    }

    private static function nameOf(AttributeAnnotation|string $annotation): string
    {
        return $annotation instanceof AttributeAnnotation ? $annotation->value : $annotation;
    }

    /**
     * @throws AssertionFailedException
     */
    private static function assertValue(string $name, mixed $value): void
    {
        $annotation = AttributeAnnotation::tryFrom($name);
        if ($annotation === null) {
            return; // Keycloak accepts any key; the library does not police what it does not model.
        }

        match ($annotation) {
            AttributeAnnotation::INPUT_TYPE => self::assertInputType($value),
            AttributeAnnotation::INPUT_OPTION_LABELS => self::assertLabels($value),
            AttributeAnnotation::INPUT_TYPE_SIZE,
            AttributeAnnotation::INPUT_TYPE_COLS,
            AttributeAnnotation::INPUT_TYPE_ROWS,
            AttributeAnnotation::INPUT_TYPE_MAXLENGTH,
            AttributeAnnotation::INPUT_TYPE_MINLENGTH => self::assertCount($value, $name),
            AttributeAnnotation::INPUT_TYPE_STEP => self::assertNumeric($value, $name),
            AttributeAnnotation::INPUT_TYPE_MIN,
            AttributeAnnotation::INPUT_TYPE_MAX => self::assertBound($value, $name),
            default => self::assertText($value, $name),
        };
    }

    /**
     * @throws AssertionFailedException
     */
    private static function assertInputType(mixed $value): void
    {
        $name = AttributeAnnotation::INPUT_TYPE->value;
        Assert::that($value)->string(sprintf('Annotation "%s" must be a string.', $name));
        /** @var string $value */
        Assert::that(InputType::tryFrom($value))->notNull(sprintf(
            'Annotation "%s" must be one of: %s.',
            $name,
            implode(', ', array_map(static fn (InputType $type): string => $type->value, InputType::cases())),
        ));
    }

    /**
     * @throws AssertionFailedException
     */
    private static function assertLabels(mixed $value): void
    {
        $name = AttributeAnnotation::INPUT_OPTION_LABELS->value;
        Assert::that($value)->isArray(sprintf('Annotation "%s" must be a map of option labels.', $name));

        /** @var array<array-key, mixed> $value */
        foreach ($value as $option => $label) {
            Assert::that((string) $option)->notBlank(sprintf('Annotation "%s" must not have a blank option.', $name));
            Assert::that($label)->string(sprintf('Annotation "%s" must map every option to a string.', $name));
        }
    }

    /**
     * @throws AssertionFailedException
     */
    private static function assertCount(mixed $value, string $name): void
    {
        Assert::that($value)->integerish(sprintf('Annotation "%s" must be an integer.', $name));
        /** @var int|string $value */
        Assert::that((int) $value)->greaterOrEqualThan(0, sprintf('Annotation "%s" must not be negative.', $name));
    }

    /**
     * @throws AssertionFailedException
     */
    private static function assertNumeric(mixed $value, string $name): void
    {
        Assert::that($value)->numeric(sprintf('Annotation "%s" must be numeric.', $name));
    }

    /**
     * `inputTypeMin`/`inputTypeMax` bound whatever the control holds, so they are a number for
     * `html5-number` but a date for `html5-date`. Only emptiness is refused.
     *
     * @throws AssertionFailedException
     */
    private static function assertBound(mixed $value, string $name): void
    {
        if (is_int($value) || is_float($value)) {
            return;
        }

        Assert::that($value)->string(sprintf('Annotation "%s" must be a string or a number.', $name));
        /** @var string $value */
        Assert::that($value)->notBlank(sprintf('Annotation "%s" must not be blank.', $name));
    }

    /**
     * @throws AssertionFailedException
     */
    private static function assertText(mixed $value, string $name): void
    {
        Assert::that($value)->string(sprintf('Annotation "%s" must be a string.', $name));
        /** @var string $value */
        Assert::that($value)->notBlank(sprintf('Annotation "%s" must not be blank.', $name));
    }
}
