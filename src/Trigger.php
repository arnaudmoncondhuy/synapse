<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Ce qui lance une tâche, tel que le code le fait : une ligne du planificateur, un intervalle, ou
 * un événement de l'application.
 *
 * Un déclencheur est le reflet du code, pas un texte posé à la main : une application peut donc
 * vérifier dans ses tests que ses déclarations collent à sa crontab et à ses messages
 * ({@see Testing\TaskCheck}).
 */
final readonly class Trigger
{
    /** Les raccourcis que les crontabs connaissent, avec l'expression qu'ils valent. */
    public const array MACROS = [
        '@yearly' => '0 0 1 1 *',
        '@annually' => '0 0 1 1 *',
        '@monthly' => '0 0 1 * *',
        '@weekly' => '0 0 * * 0',
        '@daily' => '0 0 * * *',
        '@midnight' => '0 0 * * *',
        '@hourly' => '0 * * * *',
    ];

    /** Un intervalle plus long ne se dit pas en durée : il s'écrit en expression cron. */
    public const int LONGEST_INTERVAL = 7 * 24 * 3600;

    /**
     * @param string|null $cron     l'expression cron, en cinq champs (minute, heure, jour, mois, jour de la semaine)
     * @param string|null $every    l'intervalle, en durée ISO 8601 (PT5M, PT1H, P1D)
     * @param string|null $event    ce qui arrive : le nom d'un message, d'une commande, d'un geste
     * @param string|null $command  la commande que lance le planificateur, telle que la crontab l'écrit
     * @param string|null $sentence une phrase courte qui dit ce qui la lance
     */
    private function __construct(
        public TriggerKind $kind,
        public ?string $cron = null,
        public ?string $every = null,
        public ?string $event = null,
        public ?string $command = null,
        public ?string $sentence = null,
    ) {
    }

    /**
     * L'horloge, selon une expression cron : `5 0 * * *` pour chaque nuit à 0 h 05.
     *
     * @param string|null $command la commande que la crontab lance, pour que les tests la retrouvent
     */
    public static function cron(string $expression, ?string $command = null, ?string $sentence = null): self
    {
        $expression = trim((string) preg_replace('/\s+/', ' ', $expression));
        $expression = self::MACROS[strtolower($expression)] ?? $expression;

        if (5 !== \count(explode(' ', $expression)) || 1 !== preg_match('#^[0-9A-Za-z*/,\-? ]+$#', $expression)) {
            throw new \InvalidArgumentException(\sprintf('« %s » n\'est pas une expression cron en cinq champs.', $expression));
        }

        return new self(TriggerKind::Clock, cron: $expression, command: self::text($command), sentence: self::text($sentence));
    }

    /**
     * L'horloge, à intervalle régulier, compté depuis minuit (ou depuis le lundi pour plus d'un
     * jour) : `PT10M` passe à 0 h 00, 0 h 10, 0 h 20….
     */
    public static function every(string $interval, ?string $command = null, ?string $sentence = null): self
    {
        $seconds = self::seconds($interval);

        if (null === $seconds || $seconds < 60 || $seconds > self::LONGEST_INTERVAL) {
            throw new \InvalidArgumentException(\sprintf('« %s » n\'est pas un intervalle d\'une minute à une semaine, en durée ISO 8601 (PT10M, PT1H, P1D).', $interval));
        }

        return new self(TriggerKind::Clock, every: strtoupper(trim($interval)), command: self::text($command), sentence: self::text($sentence));
    }

    /**
     * Un événement de l'application : le nom d'un message (sa classe), d'un geste ou d'une page,
     * et une phrase courte qui dit quand il arrive.
     */
    public static function event(string $name, string $sentence): self
    {
        if ('' === trim($name)) {
            throw new \InvalidArgumentException('Un événement se nomme.');
        }

        return new self(TriggerKind::Event, event: trim($name), sentence: self::text($sentence));
    }

    public function isClock(): bool
    {
        return TriggerKind::Clock === $this->kind;
    }

    /**
     * Le nombre de secondes d'une durée ISO 8601, ou nul quand elle ne se lit pas. Un mois ou une
     * année n'ont pas de durée fixe : ils se comptent à partir du 1er janvier 2026.
     */
    public static function seconds(string $interval): ?int
    {
        try {
            $parsed = new \DateInterval(strtoupper(trim($interval)));
        } catch (\Exception) {
            return null;
        }

        $from = new \DateTimeImmutable('2026-01-01 00:00:00', new \DateTimeZone('UTC'));

        return $from->add($parsed)->getTimestamp() - $from->getTimestamp();
    }

    /**
     * Une durée ISO 8601 en mots : « toutes les 2 heures », « chaque jour ».
     */
    public static function inWords(string $every): string
    {
        $seconds = self::seconds($every);

        if (null === $seconds || $seconds <= 0) {
            return 'selon l\'intervalle « '.$every.' »';
        }

        foreach ([[604_800, 'chaque semaine', 'toutes les %d semaines'], [86_400, 'chaque jour', 'tous les %d jours'], [3_600, 'chaque heure', 'toutes les %d heures'], [60, 'chaque minute', 'toutes les %d minutes']] as [$unit, $one, $many]) {
            if (0 === $seconds % $unit) {
                return 1 === intdiv($seconds, $unit) ? $one : \sprintf($many, intdiv($seconds, $unit));
            }
        }

        return \sprintf('toutes les %d secondes', $seconds);
    }

    private static function text(?string $value): ?string
    {
        return null === $value || '' === trim($value) ? null : trim($value);
    }
}
