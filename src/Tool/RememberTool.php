<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tool;

use ArnaudMoncondhuy\Synapse\Agent\Gesture;
use ArnaudMoncondhuy\Synapse\Agent\Labeled;
use ArnaudMoncondhuy\Synapse\Agent\NeedsFeature;
use ArnaudMoncondhuy\Synapse\Agent\RunScope;
use ArnaudMoncondhuy\Synapse\Feature;
use ArnaudMoncondhuy\Synapse\Memories;
use ArnaudMoncondhuy\Synapse\Memory;
use ArnaudMoncondhuy\Synapse\MemoryOrigin;
use ArnaudMoncondhuy\Synapse\MemoryScope;
use ArnaudMoncondhuy\Synapse\ToolPermission;
use Psr\Clock\ClockInterface;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;
use Symfony\AI\Platform\Tool\ToolEffectHints;
use Symfony\Component\Uid\Uuid;

/**
 * Retient une note que l'assistant relira à chaque réponse. C'est un geste : la note ne s'écrit
 * qu'une fois la personne d'accord, et un refus reste dans le fil, pour que l'assistant ne la
 * propose pas de nouveau.
 */
#[ToolPermission(ToolPermission::ANYONE)]
#[AsTool(self::NAME, 'Propose à la personne de retenir une note que tu reliras à chaque réponse : une préférence, une contrainte, un fait durable qu\'elle t\'a donné et qui servira encore. La note ne s\'écrit qu\'avec son accord. Écris-la en une ou deux phrases qui se comprennent seules, sans donnée secrète. scope vaut « person » pour ce qui la concerne elle, dans tous ses fils, ou « subject » pour ce qui concerne le sujet du fil, que toute personne ouverte sur ce sujet relira. Ne propose pas ce qui est déjà noté, ni ce qui ne vaut que pour la question du moment.', effectHints: new ToolEffectHints(readOnlyHint: false, destructiveHint: false, idempotentHint: false, openWorldHint: false))]
final readonly class RememberTool implements Gesture, NeedsFeature, Labeled
{
    public static function label(): string
    {
        return 'Retenir une note';
    }

    public const string NAME = 'remember';

    public function __construct(
        private Memories $memories,
        private RunScope $scope,
        private ClockInterface $clock,
    ) {
    }

    public static function feature(): Feature
    {
        return Feature::Memory;
    }

    public static function describe(array $arguments): string
    {
        $scope = MemoryScope::named(\is_string($arguments['scope'] ?? null) ? $arguments['scope'] : '') ?? MemoryScope::Person;
        $note = Memory::textOf(\is_string($arguments['note'] ?? null) ? $arguments['note'] : '');

        return \sprintf('Retenir %s : « %s »', $scope->label(), $note);
    }

    /**
     * @param string $note  la note, en une ou deux phrases qui se comprennent seules
     * @param string $scope « person » pour la personne, « subject » pour le sujet du fil
     */
    public function __invoke(string $note, string $scope = 'person'): string
    {
        $text = Memory::textOf($note);
        $chosen = MemoryScope::named($scope);
        $context = $this->scope->context();
        $account = $context?->account;

        if ('' === $text) {
            return 'Rien n\'a été retenu : la note était vide.';
        }

        if (null === $chosen) {
            return 'Rien n\'a été retenu : scope vaut « person » ou « subject ».';
        }

        if (null === $account) {
            return 'Rien n\'a été retenu : personne n\'est connecté.';
        }

        if (MemoryScope::Subject === $chosen && null === $context->subject) {
            return 'Rien n\'a été retenu : ce fil n\'a pas de sujet. Propose la note pour la personne.';
        }

        $this->memories->add(new Memory(
            Uuid::v7()->toRfc4122(),
            $chosen,
            MemoryScope::Person === $chosen ? $account : null,
            MemoryScope::Subject === $chosen ? $context->subject : null,
            $text,
            MemoryOrigin::Accepted,
            $account,
            $this->clock->now(),
        ));

        return \sprintf('C\'est retenu %s. Tu le reliras à chaque réponse.', $chosen->label());
    }
}
