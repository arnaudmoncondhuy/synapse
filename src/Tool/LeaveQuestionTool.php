<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tool;

use ArnaudMoncondhuy\Synapse\Agent\Labeled;
use ArnaudMoncondhuy\Synapse\Agent\QuestionQueue;
use ArnaudMoncondhuy\Synapse\FromContext;
use ArnaudMoncondhuy\Synapse\ToolPermission;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;
use Symfony\AI\Platform\Tool\ToolEffectHints;

/**
 * Laisse une question à la personne, hors de la discussion : elle la lira quand elle voudra, et
 * la réponse arrivera plus tard. Au contraire de ask_person, la réponse en cours ne s'arrête pas.
 *
 * La question est toujours celle de la personne de la réponse — le compte vient du contexte,
 * jamais du modèle — et tombe sous les bornes de la file ({@see QuestionQueue}) : une ouverte à la
 * fois, pas de doublon, pas de secret. Le nombre de questions par personne se règle comme le
 * geste leave_question (`ceilings.gestures`). L'outil écrit : après un texte venu du dehors, il
 * attend l'accord de la personne.
 */
#[ToolPermission(ToolPermission::ANYONE)]
#[AsTool(QuestionQueue::GESTURE, 'Laisse une question à la personne, qu\'elle lira plus tard, hors de cette conversation, quand une chose sur sa vie reste floue et éclairerait ce que tu feras ensuite. Elle n\'arrête pas ta réponse ; pour une réponse dont tu as besoin maintenant, prends ask_person. Une seule question, courte, écrite pour se comprendre seule, sans le reste de la conversation. Quand les réponses probables sont peu nombreuses, donne-les dans choices (deux à quatre, quelques mots chacune). reason : pourquoi tu la poses, en une phrase. Jamais de code ni de mot de passe.', effectHints: new ToolEffectHints(readOnlyHint: false, destructiveHint: false, idempotentHint: false, openWorldHint: false))]
final readonly class LeaveQuestionTool implements Labeled
{
    public static function label(): string
    {
        return 'Laisser une question';
    }

    public function __construct(
        private QuestionQueue $queue,
    ) {
    }

    /**
     * @param string       $question la question, telle que la personne la lira
     * @param list<string> $choices  les réponses probables, que la personne pourra toucher au lieu de les écrire
     * @param string|null  $reason   pourquoi elle se pose, en une phrase
     */
    public function __invoke(
        string $question,
        array $choices = [],
        ?string $reason = null,
        #[FromContext(FromContext::ACCOUNT)] string $account = '',
        #[FromContext(FromContext::SUBJECT)] ?string $subject = null,
    ): string {
        $this->queue->ask($account, $question, $choices, $subject, $reason, counted: false);

        return 'La question est laissée à la personne : elle y répondra plus tard. Continue ta réponse sans l\'attendre.';
    }
}
