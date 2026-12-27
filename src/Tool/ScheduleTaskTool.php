<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tool;

use ArnaudMoncondhuy\Synapse\Agent\Labeled;
use ArnaudMoncondhuy\Synapse\Agent\RunScope;
use ArnaudMoncondhuy\Synapse\FromContext;
use ArnaudMoncondhuy\Synapse\ScheduledTask;
use ArnaudMoncondhuy\Synapse\ScheduledTasks;
use ArnaudMoncondhuy\Synapse\ScheduledTaskState;
use ArnaudMoncondhuy\Synapse\SecretMask;
use ArnaudMoncondhuy\Synapse\ToolPermission;
use ArnaudMoncondhuy\Synapse\Trigger;
use Psr\Clock\ClockInterface;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;
use Symfony\AI\Platform\Tool\ToolEffectHints;
use Symfony\Component\Uid\Uuid;

/**
 * Programme ce que l'assistant fera plus tard, seul : une fois, à une heure dite, ou à
 * intervalles réguliers.
 *
 * La tâche est toujours celle de la personne de la réponse — le compte vient du contexte, jamais
 * du modèle —, et elle passera avec ses droits, en lecture seule. Elle reste bornée : au plus tant
 * de tâches posées par personne sur vingt-quatre heures, au plus tant en cours, pas plus souvent
 * que l'intervalle le plus court, pas plus loin qu'un an ; et chaque passage tombe sous les limites
 * de dépense. Une réponse qui a lu un texte venu du dehors ne pose rien, tant que les réglages le veulent, sans l'accord de la
 * personne, comme tout outil qui écrit.
 */
#[ToolPermission(ToolPermission::ANYONE)]
#[AsTool(self::NAME, 'Programme ce que tu feras plus tard, seul, pour la personne : une fois à une heure dite (« reviens vérifier demain à 9 h si le colis est arrivé »), ou à intervalles réguliers. Ne programme rien que la personne n\'ait demandé ou accepté. title : quelques mots qui disent de quoi il s\'agit. instruction : ce que tu devras faire et ce qui mérite d\'être dit, écrit pour se comprendre seul, sans le reste de la conversation. at : la date et l\'heure du premier passage, à l\'heure locale, au format 2026-12-20T09:00. every : pour répéter, l\'intervalle en durée ISO 8601 (PT6H, P1D, P1W) ; vide pour une seule fois. L\'heure venue, tu ne pourras que lire, et ce que tu diras arrivera dans cette conversation.', effectHints: new ToolEffectHints(readOnlyHint: false, destructiveHint: false, idempotentHint: false, openWorldHint: false))]
final readonly class ScheduleTaskTool implements Labeled
{
    public const string NAME = 'schedule_task';

    /** Le plus loin qu'une tâche se pose, en jours. */
    public const int FARTHEST_DAYS = 366;

    public static function label(): string
    {
        return 'Programmer pour plus tard';
    }

    /**
     * @param int         $perDay   le plus de tâches qu'une personne pose sur vingt-quatre heures
     * @param int         $active   le plus de tâches en cours pour une personne
     * @param int         $shortest l'intervalle le plus court d'une tâche répétée, en minutes
     * @param string|null $purpose  la valeur de l'usage sous lequel toute tâche passe ; nul, celui de la réponse qui la pose
     */
    public function __construct(
        private ScheduledTasks $tasks,
        private RunScope $scope,
        private ClockInterface $clock,
        private \DateTimeZone $zone,
        private int $perDay = 10,
        private int $active = 20,
        private int $shortest = 60,
        private ?string $purpose = null,
    ) {
    }

    /**
     * @param string      $title       quelques mots qui disent de quoi il s'agit
     * @param string      $instruction ce qu'il faudra faire, écrit pour se comprendre seul
     * @param string      $at          le premier passage, à l'heure locale : 2026-12-20T09:00
     * @param string|null $every       l'intervalle entre deux passages, en durée ISO 8601 ; vide pour une seule fois
     */
    public function __invoke(
        string $title,
        string $instruction,
        string $at,
        ?string $every = null,
        #[FromContext(FromContext::ACCOUNT)] string $account = '',
        #[FromContext(FromContext::SUBJECT)] ?string $subject = null,
        #[FromContext(FromContext::CONVERSATION)] ?string $conversation = null,
    ): string {
        $now = $this->clock->now();
        $title = SecretMask::cut(SecretMask::hide(trim((string) preg_replace('/\s+/', ' ', $title))), ScheduledTask::TITLE_LENGTH);
        $instruction = SecretMask::cut(SecretMask::hide(trim($instruction)), ScheduledTask::INSTRUCTION_LENGTH);
        $every = null === $every || '' === trim($every) ? null : strtoupper(trim($every));
        $purpose = $this->purpose ?? (null === $this->scope->purpose() ? null : (string) $this->scope->purpose()->value);

        if ('' === $account) {
            return 'Rien n\'a été programmé : personne n\'est connecté.';
        }

        if ('' === $title || '' === $instruction) {
            return 'Rien n\'a été programmé : il faut un titre et une consigne.';
        }

        if (null === $purpose) {
            return 'Rien n\'a été programmé : cela ne se fait pas d\'ici.';
        }

        $first = $this->moment($at);

        if (null === $first) {
            return \sprintf('Rien n\'a été programmé : « %s » n\'est pas une date et une heure au format 2026-12-20T09:00.', $at);
        }

        if ($first <= $now->modify('-1 minute')) {
            return \sprintf('Rien n\'a été programmé : %s est passé. Il est maintenant %s.', $this->said($first), $this->said($now));
        }

        if ($first > $now->modify(\sprintf('+%d days', self::FARTHEST_DAYS))) {
            return 'Rien n\'a été programmé : c\'est au plus un an à l\'avance.';
        }

        if (null !== $every) {
            $seconds = Trigger::seconds($every);

            if (null === $seconds || $seconds <= 0) {
                return \sprintf('Rien n\'a été programmé : « %s » n\'est pas un intervalle en durée ISO 8601 (PT6H, P1D, P1W).', $every);
            }

            if ($seconds < $this->shortest * 60) {
                return \sprintf('Rien n\'a été programmé : rien ne se répète plus souvent que toutes les %d minutes.', $this->shortest);
            }
        }

        if ($this->tasks->activeCount($account) >= $this->active) {
            return \sprintf('Rien n\'a été programmé : la personne a déjà %d tâches programmées en cours, le plus permis. Elle peut en arrêter une.', $this->active);
        }

        if ($this->tasks->postedSince($account, $now->modify('-1 day')) >= $this->perDay) {
            return \sprintf('Rien n\'a été programmé : %d tâches ont déjà été programmées ces dernières vingt-quatre heures, le plus permis.', $this->perDay);
        }

        $this->tasks->add(new ScheduledTask(
            Uuid::v7()->toRfc4122(),
            $account,
            $conversation,
            $subject,
            $purpose,
            $title,
            $instruction,
            $every,
            max($first, $now),
            ScheduledTaskState::Active,
            $now,
            $this->scope->context()?->run,
        ));

        return \sprintf(
            'C\'est programmé : « %s », %s%s (heure de %s). La personne peut l\'arrêter quand elle veut.',
            $title,
            $this->said($first),
            null === $every ? '' : ', puis '.Trigger::inWords($every),
            $this->zone->getName(),
        );
    }

    /**
     * Un moment écrit en ISO 8601, à l'heure locale quand il ne dit pas son décalage.
     */
    private function moment(string $at): ?\DateTimeImmutable
    {
        $at = trim($at);

        if (1 !== preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(:\d{2})?(Z|[+-]\d{2}:?\d{2})?$/', $at)) {
            return null;
        }

        try {
            $moment = new \DateTimeImmutable($at, $this->zone);
        } catch (\Exception) {
            return null;
        }

        return $moment->setTimezone($this->clock->now()->getTimezone());
    }

    private function said(\DateTimeImmutable $at): string
    {
        return 'le '.$at->setTimezone($this->zone)->format('d/m/Y à H:i');
    }
}
