<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Gateway;

use ArnaudMoncondhuy\Synapse\BriefReading;
use ArnaudMoncondhuy\Synapse\CallContext;
use ArnaudMoncondhuy\Synapse\Exchange;
use ArnaudMoncondhuy\Synapse\ModelRoute;
use ArnaudMoncondhuy\Synapse\Origin;
use ArnaudMoncondhuy\Synapse\Purpose;
use ArnaudMoncondhuy\Synapse\Role;

/**
 * Un appel parti et pas encore écrit au journal.
 *
 * @internal
 */
final readonly class OpenCall
{
    public function __construct(
        public Purpose $purpose,
        public ModelRoute $route,
        public Exchange $exchange,
        public CallContext $context,
        public \DateTimeImmutable $startedAt,
        public int $startedNs,
        public TraceDraft $draft = new TraceDraft(),
        public ?Role $role = null,
        public ?int $searches = null,
        public ?Origin $origin = null,
        public ?BriefReading $brief = null,
        public bool $bare = false,
        public ?QuotaWaits $waits = null,
    ) {
    }
}
