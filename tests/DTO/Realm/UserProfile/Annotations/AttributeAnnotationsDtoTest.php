<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Tests\DTO\Realm\UserProfile\Annotations;

use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Annotations\AttributeAnnotation;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Annotations\AttributeAnnotationsDto;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Annotations\InputType;
use Assert\AssertionFailedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AttributeAnnotationsDtoTest extends TestCase
{
    /**
     * One written value per modelled annotation; {@see self::testEveryModelledAnnotationIsRead()}
     * keeps this in step with the enum.
     *
     * @return array<string, mixed>
     */
    private static function everyAnnotation(): array
    {
        return [
            'inputType' => 'html5-number',
            'inputTypePlaceholder' => 'Amount',
            'inputHelperTextBefore' => 'before',
            'inputHelperTextAfter' => 'after',
            'inputOptionLabels' => ['a' => 'Alpha'],
            'inputOptionLabelsI18nPrefix' => 'profile.option',
            'inputTypeSize' => '5',
            'inputTypeCols' => 40,
            'inputTypeRows' => '4',
            'inputTypeMaxlength' => '10',
            'inputTypeMinlength' => 2,
            'inputTypeMax' => '100',
            'inputTypeMin' => '1',
            'inputTypeStep' => '0.5',
            'inputTypePattern' => '[0-9]+',
            'kcNumberFormat' => '## ###',
            'kcNumberUnFormat' => ' ',
        ];
    }

    public function testTypedReadsOfEveryModelledAnnotation(): void
    {
        $dto = AttributeAnnotationsDto::fromKeycloakArray(self::everyAnnotation());

        self::assertSame(InputType::HTML5_NUMBER, $dto->getInputType());
        self::assertSame('html5-number', $dto->getInputTypeValue());
        self::assertSame('Amount', $dto->getPlaceholder());
        self::assertSame('before', $dto->getHelperTextBefore());
        self::assertSame('after', $dto->getHelperTextAfter());
        self::assertSame(['a' => 'Alpha'], $dto->getOptionLabels());
        self::assertSame('profile.option', $dto->getOptionLabelsI18nPrefix());
        self::assertSame(5, $dto->getSize());
        self::assertSame(40, $dto->getCols());
        self::assertSame(4, $dto->getRows());
        self::assertSame(10, $dto->getMaxLength());
        self::assertSame(2, $dto->getMinLength());
        self::assertSame('100', $dto->getMax());
        self::assertSame('1', $dto->getMin());
        self::assertSame(0.5, $dto->getStep());
        self::assertSame('[0-9]+', $dto->getPattern());
        self::assertSame('## ###', $dto->getNumberFormat());
        self::assertSame(' ', $dto->getNumberUnFormat());
        self::assertSame(17, $dto->count());
        self::assertSame([], $dto->getExtra());
    }

    /**
     * Adding a case to the enum without a typed read, or vice versa, fails here.
     */
    public function testEveryModelledAnnotationIsRead(): void
    {
        self::assertSame(
            array_map(static fn (AttributeAnnotation $case): string => $case->value, AttributeAnnotation::cases()),
            array_keys(self::everyAnnotation()),
        );
    }

    public function testEmptyCollection(): void
    {
        $dto = AttributeAnnotationsDto::of();

        self::assertTrue($dto->isEmpty());
        self::assertSame(0, $dto->count());
        self::assertSame([], $dto->toKeycloakArray());
        self::assertNull($dto->getInputType());
        self::assertSame([], $dto->getOptionLabels());
    }

    public function testUnknownKeysArePreservedAndReadableAsExtra(): void
    {
        $dto = AttributeAnnotationsDto::of([
            'inputType' => 'text',
            'acme-custom' => ['nested' => true],
        ]);

        self::assertSame(['acme-custom' => ['nested' => true]], $dto->getExtra());
        self::assertSame(['nested' => true], $dto->get('acme-custom'));
        self::assertTrue($dto->has('acme-custom'));
        self::assertSame(
            ['inputType' => 'text', 'acme-custom' => ['nested' => true]],
            $dto->toKeycloakArray(),
        );
    }

    /**
     * The Admin Console writes numeric settings as strings while a JSON import may use numbers;
     * re-saving a realm must not rewrite whichever was chosen.
     */
    public function testScalarRepresentationSurvivesAReadModifyWriteCycle(): void
    {
        $dto = AttributeAnnotationsDto::fromKeycloakArray(['inputTypeSize' => '5', 'inputTypeCols' => 40]);

        self::assertSame(['inputTypeSize' => '5', 'inputTypeCols' => 40], $dto->toKeycloakArray());
        self::assertSame(5, $dto->getSize());
        self::assertSame(40, $dto->getCols());
    }

    public function testWithSetsAndReplacesByKey(): void
    {
        $dto = AttributeAnnotationsDto::of(['inputType' => 'text'])
            ->with(AttributeAnnotation::INPUT_TYPE_PLACEHOLDER, 'Name')
            ->with(AttributeAnnotation::INPUT_TYPE, 'textarea');

        self::assertSame(
            ['inputType' => 'textarea', 'inputTypePlaceholder' => 'Name'],
            $dto->toKeycloakArray(),
        );
    }

    public function testWithAcceptsABackedEnumAsTheValue(): void
    {
        $dto = AttributeAnnotationsDto::of()->with(AttributeAnnotation::INPUT_TYPE, InputType::SELECT);

        self::assertSame(['inputType' => 'select'], $dto->toKeycloakArray());
        self::assertSame(InputType::SELECT, $dto->getInputType());
    }

    public function testWithoutRemovesAKeyAndIgnoresAnAbsentOne(): void
    {
        $dto = AttributeAnnotationsDto::of(['inputType' => 'text', 'acme' => 'x']);

        self::assertSame(['acme' => 'x'], $dto->without(AttributeAnnotation::INPUT_TYPE)->toKeycloakArray());
        self::assertSame(['inputType' => 'text'], $dto->without('acme')->toKeycloakArray());
        self::assertSame(2, $dto->without(AttributeAnnotation::INPUT_TYPE_ROWS)->count());
    }

    public function testWithAndWithoutDoNotMutateTheOriginal(): void
    {
        $dto = AttributeAnnotationsDto::of(['inputType' => 'text']);

        $dto->with(AttributeAnnotation::INPUT_TYPE_ROWS, 3);
        $dto->without(AttributeAnnotation::INPUT_TYPE);

        self::assertSame(['inputType' => 'text'], $dto->toKeycloakArray());
    }

    /**
     * @param array<string, mixed> $annotations
     */
    #[DataProvider('invalidDeclarationProvider')]
    public function testInvalidDeclarationIsRejected(array $annotations): void
    {
        $this->expectException(AssertionFailedException::class);

        AttributeAnnotationsDto::of($annotations);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidDeclarationProvider(): iterable
    {
        yield 'misspelled input type' => [['inputType' => 'selectt']];
        yield 'input type of the wrong php type' => [['inputType' => 5]];
        yield 'option labels that are not a map' => [['inputOptionLabels' => 'alpha']];
        yield 'option label that is not a string' => [['inputOptionLabels' => ['a' => 5]]];
        yield 'non-numeric size' => [['inputTypeSize' => 'big']];
        yield 'fractional size' => [['inputTypeSize' => '1.5']];
        yield 'negative rows' => [['inputTypeRows' => -1]];
        yield 'non-numeric step' => [['inputTypeStep' => 'tiny']];
        yield 'blank placeholder' => [['inputTypePlaceholder' => '']];
        yield 'helper text that is not a string' => [['inputHelperTextBefore' => ['a']]];
        yield 'blank bound' => [['inputTypeMin' => '']];
        yield 'bound that is not a scalar' => [['inputTypeMax' => ['a']]];
        yield 'blank key' => [['' => 'x']];
    }

    /**
     * `inputTypeMin`/`inputTypeMax` bound whatever the control holds, so a date is as valid as a
     * number and the declaration must not insist on one.
     */
    public function testBoundsAcceptDatesAndNumbersAlike(): void
    {
        $dto = AttributeAnnotationsDto::of([
            'inputType' => 'html5-date',
            'inputTypeMin' => '2020-01-01',
            'inputTypeMax' => '2030-12-31',
        ]);

        self::assertSame('2020-01-01', $dto->getMin());
        self::assertSame('2030-12-31', $dto->getMax());

        // A numeric bound is accepted too, and read back as written.
        $numeric = AttributeAnnotationsDto::of(['inputTypeMin' => 0, 'inputTypeMax' => 10.5]);
        self::assertSame('0', $numeric->getMin());
        self::assertSame('10.5', $numeric->getMax());
        self::assertSame(['inputTypeMin' => 0, 'inputTypeMax' => 10.5], $numeric->toKeycloakArray());
    }

    /**
     * Reading a realm must never fail, so hydration keeps values the declaration would refuse.
     */
    public function testHydrationKeepsValuesTheDeclarationWouldRefuse(): void
    {
        $dto = AttributeAnnotationsDto::fromKeycloakArray([
            'inputType' => 'html5-week',
            'inputTypeSize' => 'big',
            'inputOptionLabels' => 'not-a-map',
        ]);

        self::assertSame(
            ['inputType' => 'html5-week', 'inputTypeSize' => 'big', 'inputOptionLabels' => 'not-a-map'],
            $dto->toKeycloakArray(),
        );
        // Unmodelled or unusable values are reported as absent rather than guessed.
        self::assertSame('html5-week', $dto->getInputTypeValue());
        self::assertNull($dto->getInputType());
        self::assertNull($dto->getSize());
        self::assertSame([], $dto->getOptionLabels());
    }

    public function testHydrationStillRejectsAKeyThatIsNotAString(): void
    {
        $this->expectException(AssertionFailedException::class);

        AttributeAnnotationsDto::fromKeycloakArray(['' => 'x']);
    }

    public function testInputTypeKnowsWhichControlsHaveOptions(): void
    {
        self::assertTrue(InputType::SELECT->hasOptions());
        self::assertTrue(InputType::MULTISELECT_CHECKBOXES->hasOptions());
        self::assertFalse(InputType::TEXT->hasOptions());

        self::assertTrue(InputType::MULTISELECT->isMultivalued());
        self::assertFalse(InputType::SELECT->isMultivalued());
    }
}
