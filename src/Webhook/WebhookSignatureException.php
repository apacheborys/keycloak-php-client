<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Webhook;

use RuntimeException;

/**
 * The webhook request is not signed by Keycloak with one of the expected secrets. Answer 401.
 * The message names the reason only: never the header, the body or a secret.
 */
final class WebhookSignatureException extends RuntimeException
{
    public function __construct(private readonly WebhookSignatureFailure $reason)
    {
        parent::__construct('Webhook signature refused: ' . $reason->value);
    }

    public function getReason(): WebhookSignatureFailure
    {
        return $this->reason;
    }
}
