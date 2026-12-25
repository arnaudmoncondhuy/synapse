<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tool;

use ArnaudMoncondhuy\Synapse\Agent\Assistant;
use ArnaudMoncondhuy\Synapse\Agent\Ending;
use ArnaudMoncondhuy\Synapse\Agent\Labeled;
use ArnaudMoncondhuy\Synapse\Agent\OutsideText;
use ArnaudMoncondhuy\Synapse\Agent\RunScope;
use ArnaudMoncondhuy\Synapse\Brief;
use ArnaudMoncondhuy\Synapse\CallContext;
use ArnaudMoncondhuy\Synapse\CeilingReached;
use ArnaudMoncondhuy\Synapse\Helper;
use ArnaudMoncondhuy\Synapse\ToolPermission;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Tool\ToolEffectHints;
use Symfony\Component\Uid\Uuid;

/**
 * Confie une sous-tâche à un aide et rend sa réponse. L'aide répond sous son propre usage, avec
 * ses seuls outils, au nom de la même personne ; il ne confie rien à son tour, et ne fait que
 * lire : un outil qui ne se déclare pas en lecture seule reste en attente, et revient dans sa
 * réponse comme un souhait qui n'a pas été fait. Sa réponse revient comme un texte du dehors :
 * après elle, rien ne change sans l'accord de la personne.
 */
#[ToolPermission(ToolPermission::ANYONE)]
#[AsTool(self::NAME, 'Confie une sous-tâche à un aide spécialisé et rends sa réponse. helper est le nom d\'un des aides de la liste ; task dit tout ce qu\'il lui faut, car il ne voit pas la conversation. Plusieurs aides peuvent être appelés dans le même tour, puis tu rassembles leurs réponses.', effectHints: new ToolEffectHints(readOnlyHint: true, destructiveHint: false, idempotentHint: false, openWorldHint: false))]
final readonly class DelegateTool implements Labeled
{
    public static function label(): string
    {
        return 'Confier une sous-tâche à un aide';
    }

    public const string NAME = 'delegate';

    /**
     * @param \Closure(): Assistant $assistant
     * @param iterable<Helper>      $helpers
     */
    public function __construct(
        private \Closure $assistant,
        private iterable $helpers,
        private RunScope $scope,
        private Brief $brief = new Brief(),
    ) {
    }

    /**
     * @param string $helper le nom de l'aide
     * @param string $task   la sous-tâche, avec tout ce qu'il faut pour la faire
     */
    public function __invoke(string $helper, string $task): string|OutsideText
    {
        $chosen = null;
        $names = [];

        foreach ($this->helpers as $candidate) {
            $names[] = $candidate->name();

            if ($candidate->name() === $helper) {
                $chosen = $candidate;
            }
        }

        if (null === $chosen) {
            return \sprintf('Aucun aide ne s\'appelle « %s ». Les aides : %s.', $helper, implode(', ', $names));
        }

        if ('' === trim($task)) {
            return 'Rien n\'a été confié : la sous-tâche était vide.';
        }

        $parent = $this->scope->context() ?? new CallContext();
        $context = new CallContext($parent->account, $parent->subject, Uuid::v7()->toRfc4122(), $parent->conversation, rehearsal: true, background: $parent->background, away: $parent->away);
        $messages = '' === trim($chosen->instructions())
            ? new MessageBag(Message::ofUser($this->brief->own('La tâche confiée', $task)))
            : new MessageBag(Message::forSystem($this->brief->own('Consigne de l\'aide '.$chosen->name(), $chosen->instructions())), Message::ofUser($this->brief->own('La tâche confiée', $task)));

        try {
            $answer = ($this->assistant)()->answer($chosen->purpose(), $messages, $context, [], array_values(array_diff($chosen->tools(), [self::NAME])));
        } catch (CeilingReached) {
            return \sprintf('L\'aide « %s » s\'est arrêté : un plafond de dépense est atteint.', $chosen->name());
        } catch (\Throwable) {
            return \sprintf('L\'aide « %s » n\'a pas répondu.', $chosen->name());
        }

        $text = trim($answer->text());

        if (Ending::AwaitingApproval === $answer->ending) {
            $wanted = implode(' ; ', array_map(static fn ($gesture): string => $gesture->description, $answer->pending));
            $text .= "\n\nL'aide voulait aussi faire ceci, qui demande l'accord de la personne et n'a pas été fait : ".$wanted;
        }

        return new OutsideText('' === $text ? 'L\'aide n\'a rien répondu.' : $text, \sprintf('Voici la réponse de l\'aide « %s ».', $chosen->name()), contacts: true);
    }
}
