<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Routing;

use ArnaudMoncondhuy\Synapse\LinkCheck;
use Symfony\Component\Routing\Exception\MethodNotAllowedException;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Component\Routing\Matcher\UrlMatcherInterface;

/**
 * Une adresse de l'application mène quelque part quand une de ses routes y répond : la route
 * existe, pas forcément la fiche qu'elle vise.
 */
final readonly class RouterLinkCheck implements LinkCheck
{
    public function __construct(
        private UrlMatcherInterface $router,
    ) {
    }

    public function exists(string $path): bool
    {
        try {
            $this->router->match($path);

            return true;
        } catch (MethodNotAllowedException) {
            return true;
        } catch (ResourceNotFoundException) {
            return false;
        }
    }
}
