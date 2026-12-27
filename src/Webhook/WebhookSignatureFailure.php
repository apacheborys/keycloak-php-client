<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Webhook;

/**
 * Why a webhook signature was refused. The value is a stable reason code, safe to log and to count.
 */
enum WebhookSignatureFailure: string
{
    /** The header is missing, too long, or not "t=<unix seconds>,v1=<hex>". */
    case Malformed = 'malformed';

    /** The timestamp is older than the replay window. */
    case Expired = 'expired';

    /** The timestamp is further in the future than the replay window allows. */
    case FromTheFuture = 'from_the_future';

    /** No secret gives the signature: the body was changed or the secret is wrong. */
    case Mismatch = 'mismatch';
}
