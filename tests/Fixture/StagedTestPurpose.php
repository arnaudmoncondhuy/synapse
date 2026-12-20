<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture;

use ArnaudMoncondhuy\Synapse\LabelledPurpose;
use ArnaudMoncondhuy\Synapse\NeedsAbilities;
use ArnaudMoncondhuy\Synapse\Role;
use ArnaudMoncondhuy\Synapse\Stage;
use ArnaudMoncondhuy\Synapse\StagedPurpose;
use ArnaudMoncondhuy\Synapse\Thinking;

/**
 * Des tâches à étages : la discussion qui répond vite puis passe la main aux outils, le réveil qui
 * trie puis réfléchit, le soin d'une note qui monte de niveau avec son retard.
 */
enum StagedTestPurpose: string implements LabelledPurpose, NeedsAbilities, StagedPurpose
{
    case Chat = 'chat';
    case Wake = 'wake';
    case Care = 'note_care';
    case Voice = 'voice';
    case Memory = 'memory';

    public function role(): Role
    {
        return match ($this) {
            self::Wake => Role::Standard,
            self::Chat, self::Care, self::Voice, self::Memory => Role::Light,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Chat => 'Répondre dans la discussion',
            self::Wake => 'Se réveiller',
            self::Care => 'Soigner une note qui traîne',
            self::Voice => 'Dire une réponse à voix haute',
            self::Memory => 'Chercher dans la mémoire',
        };
    }

    public function needs(): array
    {
        return self::Wake === $this ? [self::AUDIO] : [];
    }

    public function stages(): array
    {
        return match ($this) {
            self::Chat => [new Stage('quick', label: 'Répondre vite'), new Stage('tools', Role::Standard, label: 'Avec les outils')],
            self::Wake => [new Stage('triage', Role::Light, label: 'Trier'), new Stage('thinking', label: 'Réfléchir')],
            self::Care => [
                new Stage('effort-1', thinking: Thinking::Low, label: 'Premier effort'),
                new Stage('effort-2', Role::Standard, Thinking::Low, 'Deuxième effort'),
                new Stage('effort-3', Role::Strong, Thinking::Medium, 'Troisième effort'),
            ],
            self::Voice, self::Memory => [],
        };
    }
}
