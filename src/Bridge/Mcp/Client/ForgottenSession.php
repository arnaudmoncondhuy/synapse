<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Mcp\Client;

/**
 * Le serveur ne connaît plus la session : elle se rouvre.
 *
 * @internal
 */
final class ForgottenSession extends \RuntimeException
{
}
