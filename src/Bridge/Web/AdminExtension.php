<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Web;

use ArnaudMoncondhuy\Synapse\PurposeNames;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;
use Twig\TwigFunction;
use Twig\TwigTest;

/**
 * Ce que les gabarits des pages de suivi demandent, et qu'une page de l'application posée dans
 * leur cadre reçoit aussi.
 *
 * `valeur|synapse_purpose` rend le nom lisible d'un usage, `étage|synapse_stage(valeur)` celui d'un
 * de ses étages ; `valeur is synapse_labelled_purpose`
 * dit si l'application lui en donne un, pour montrer la valeur à côté. `synapse_admin_tabs()` rend
 * les onglets que l'application ajoute après ceux du paquet, et `synapse_admin_layout()` le
 * gabarit que les pages étendent.
 */
final class AdminExtension extends AbstractExtension
{
    /**
     * @param list<array{label: string, route: string}> $tabs les onglets de l'application, dans l'ordre
     */
    public function __construct(
        private readonly PurposeNames $names,
        private readonly string $layout,
        private readonly array $tabs = [],
    ) {
    }

    public function getFilters(): array
    {
        return [
            new TwigFilter('synapse_purpose', $this->names->name(...)),
            new TwigFilter('synapse_stage', fn (string $stage, string $purpose): string => $this->names->stage($purpose, $stage)),
        ];
    }

    public function getTests(): array
    {
        return [new TwigTest('synapse_labelled_purpose', fn (mixed $value): bool => \is_string($value) && null !== $this->names->label($value))];
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('synapse_admin_tabs', fn (): array => $this->tabs),
            new TwigFunction('synapse_admin_layout', fn (): string => $this->layout),
        ];
    }
}
