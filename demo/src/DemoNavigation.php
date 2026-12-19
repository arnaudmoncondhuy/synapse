<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Demo;

use ArnaudMoncondhuy\Synapse\Feature;
use ArnaudMoncondhuy\Synapse\Features;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Ce que la barre latérale de la démonstration montre : les pages de l'assistant que
 * l'application offre.
 */
final class DemoNavigation extends AbstractExtension
{
    public function __construct(private readonly Features $features)
    {
    }

    public function getFunctions(): array
    {
        return [new TwigFunction('demo_offers', $this->offers(...))];
    }

    /**
     * @return array{memory: bool, initiatives: bool, admin: bool}
     */
    public function offers(): array
    {
        $offered = $this->features->offered();

        return [
            'memory' => \in_array(Feature::Memory, $offered, true),
            'initiatives' => \in_array(Feature::Wakes, $offered, true),
            'admin' => true,
        ];
    }
}
