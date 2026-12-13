<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Annotations;

/**
 * Annotation keys Keycloak understands on a user-profile attribute.
 *
 * Annotations drive how the attribute is rendered on the login, registration and account forms.
 * Unlike validators, Keycloak does not publish them anywhere at runtime and accepts any key, so this
 * enum lists the documented ones; keys outside it are carried through untouched.
 */
enum AttributeAnnotation: string
{
    /** Form control to render; see {@see InputType}. */
    case INPUT_TYPE = 'inputType';

    /** Placeholder shown in an empty field. */
    case INPUT_TYPE_PLACEHOLDER = 'inputTypePlaceholder';

    /** Help text rendered before (above) the field. */
    case INPUT_HELPER_TEXT_BEFORE = 'inputHelperTextBefore';

    /** Help text rendered after (below) the field. */
    case INPUT_HELPER_TEXT_AFTER = 'inputHelperTextAfter';

    /** Labels of the options of a select/multiselect, keyed by option value. */
    case INPUT_OPTION_LABELS = 'inputOptionLabels';

    /** i18n bundle prefix the option labels are resolved against. */
    case INPUT_OPTION_LABELS_I18N_PREFIX = 'inputOptionLabelsI18nPrefix';

    /** Visible size of a select/multiselect. */
    case INPUT_TYPE_SIZE = 'inputTypeSize';

    /** Columns of a textarea. */
    case INPUT_TYPE_COLS = 'inputTypeCols';

    /** Rows of a textarea. */
    case INPUT_TYPE_ROWS = 'inputTypeRows';

    /** Maximum number of characters accepted by the control. */
    case INPUT_TYPE_MAXLENGTH = 'inputTypeMaxlength';

    /** Minimum number of characters accepted by the control. */
    case INPUT_TYPE_MINLENGTH = 'inputTypeMinlength';

    /** Upper bound of a number, range or date control. */
    case INPUT_TYPE_MAX = 'inputTypeMax';

    /** Lower bound of a number, range or date control. */
    case INPUT_TYPE_MIN = 'inputTypeMin';

    /** Granularity of a number or range control. */
    case INPUT_TYPE_STEP = 'inputTypeStep';

    /** HTML5 pattern attribute of the control. */
    case INPUT_TYPE_PATTERN = 'inputTypePattern';

    /** Display format applied to a number, for example `## ###`. */
    case KC_NUMBER_FORMAT = 'kcNumberFormat';

    /** Characters stripped from a formatted number before it is stored. */
    case KC_NUMBER_UNFORMAT = 'kcNumberUnFormat';
}
