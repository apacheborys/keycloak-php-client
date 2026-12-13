<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\Annotations;

/**
 * Form controls Keycloak can render for an attribute, the value set of the `inputType` annotation.
 *
 * Declaring an input type outside this list is refused, which catches a typo that Keycloak would
 * otherwise ignore silently while falling back to a plain text field. Reading is unaffected: a value
 * this enum does not know is still carried through, see {@see AttributeAnnotationsDto}.
 */
enum InputType: string
{
    case TEXT = 'text';
    case TEXTAREA = 'textarea';
    case SELECT = 'select';
    case SELECT_RADIOBUTTONS = 'select-radiobuttons';
    case MULTISELECT = 'multiselect';
    case MULTISELECT_CHECKBOXES = 'multiselect-checkboxes';
    case HTML5_EMAIL = 'html5-email';
    case HTML5_TEL = 'html5-tel';
    case HTML5_URL = 'html5-url';
    case HTML5_NUMBER = 'html5-number';
    case HTML5_RANGE = 'html5-range';
    case HTML5_DATETIME_LOCAL = 'html5-datetime-local';
    case HTML5_DATE = 'html5-date';
    case HTML5_MONTH = 'html5-month';
    case HTML5_TIME = 'html5-time';
    case HIDDEN = 'hidden';

    /**
     * Whether the control takes its values from a fixed list, in which case Keycloak renders the
     * options of the `options` validator and labels them with `inputOptionLabels`.
     */
    public function hasOptions(): bool
    {
        return match ($this) {
            self::SELECT,
            self::SELECT_RADIOBUTTONS,
            self::MULTISELECT,
            self::MULTISELECT_CHECKBOXES => true,
            default => false,
        };
    }

    public function isMultivalued(): bool
    {
        return $this === self::MULTISELECT || $this === self::MULTISELECT_CHECKBOXES;
    }
}
