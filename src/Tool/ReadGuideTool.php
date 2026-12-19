<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tool;

use ArnaudMoncondhuy\Synapse\Agent\Labeled;
use ArnaudMoncondhuy\Synapse\ToolPermission;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;
use Symfony\AI\Platform\Tool\ToolEffectHints;

/**
 * Ouvre une fiche de méthode : comment mener une demande courante, quels outils prendre et dans
 * quel ordre.
 */
#[ToolPermission(ToolPermission::ANYONE)]
#[AsTool('read_guide', 'Ouvre une fiche de méthode, qui dit comment mener une demande courante : quels outils prendre, dans quel ordre, et ce qu\'il ne faut pas faire. Avec un nom vide, rend la liste des fiches et quand ouvrir chacune. À ouvrir au début d\'une demande qui correspond à une fiche, avant d\'agir.', effectHints: new ToolEffectHints(readOnlyHint: true, openWorldHint: false))]
final readonly class ReadGuideTool implements Labeled
{
    public static function label(): string
    {
        return 'Ouvrir une fiche de méthode';
    }

    public function __construct(
        private GuideBook $guides,
    ) {
    }

    /**
     * @param string $name le nom de la fiche ; vide, la liste des fiches
     */
    public function __invoke(string $name = ''): string
    {
        $index = $this->guides->index();

        if ('' === $name) {
            if ([] === $index) {
                return 'Aucune fiche de méthode n\'est écrite pour cette application.';
            }

            return "Les fiches de méthode :\n".implode("\n", array_map(static fn (string $guide, string $when): string => '- '.$guide.' : '.$when, array_keys($index), $index));
        }

        return $this->guides->read($name)
            ?? \sprintf('Aucune fiche ne s\'appelle « %s ». Les fiches : %s.', $name, [] === $index ? 'aucune' : implode(', ', array_keys($index)));
    }
}
