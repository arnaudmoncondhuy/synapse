<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Web;

use ArnaudMoncondhuy\Synapse\Agent\Labeled;
use ArnaudMoncondhuy\Synapse\Agent\QuestionQueue;
use ArnaudMoncondhuy\Synapse\CallGrouping;
use ArnaudMoncondhuy\Synapse\CallLog;
use ArnaudMoncondhuy\Synapse\CallQuery;
use ArnaudMoncondhuy\Synapse\Currency;
use ArnaudMoncondhuy\Synapse\Gateway\GestureQuota;
use ArnaudMoncondhuy\Synapse\Memory\RevisionBounds;
use ArnaudMoncondhuy\Synapse\Outcome;
use ArnaudMoncondhuy\Synapse\Purpose;
use ArnaudMoncondhuy\Synapse\PurposeNames;
use ArnaudMoncondhuy\Synapse\Schedule\Timing;
use ArnaudMoncondhuy\Synapse\Settings;
use ArnaudMoncondhuy\Synapse\SettingsStore;
use Psr\Clock\ClockInterface;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;

/**
 * Les limites en cartes simples : un nom court, la part déjà prise, une barre et ce qui dit sa
 * fenêtre (« Réinitialisation à minuit », « Sur la dernière heure »). La valeur exacte et la portée
 * précise vont dans le détail de la carte. Les mêmes cartes servent à la page d'administration,
 * avec toutes les limites, et à la personne, avec seulement celles qui s'appliquent à elle.
 *
 * Le jour des limites est celui que comptent les plafonds, sur l'horloge du paquet ; son heure de
 * réinitialisation se dit dans le fuseau de l'application, celui des tâches.
 */
final readonly class LimitCards
{
    /** À partir de cette part, la barre passe à l'orange ; puis au rouge. */
    public const int WARNING = 70;

    public const int DANGER = 90;

    /** Combien de personnes le détail d'une carte nomme au plus. */
    private const int PEOPLE = 20;

    /** Le nom des gestes que le paquet compte lui-même, sans qu'un outil de l'assistant le porte. */
    public const array GESTURES = [
        RevisionBounds::PERSON_CHANGES => 'Informations corrigées par l\'assistant',
        QuestionQueue::GESTURE => 'Questions laissées par l\'assistant',
    ];

    /**
     * @param class-string<Purpose> $purposes
     * @param array<string, string> $gestureNames le nom que l'application donne à un geste, par son nom compté
     */
    public function __construct(
        private SettingsStore $store,
        private CallLog $log,
        private ClockInterface $clock,
        private string $purposes,
        private ?GestureQuota $quota = null,
        private PurposeNames $names = new PurposeNames(),
        private ?ToolboxInterface $toolbox = null,
        private Timing $timing = new Timing(),
        private array $gestureNames = [],
    ) {
    }

    /**
     * Toutes les limites, rangées sous deux titres, avec la prévision du jour.
     *
     * @return array{forecast: ?string, groups: list<array{title: string, cards: list<array<string, mixed>>}>}|null
     */
    public function all(): ?array
    {
        $settings = $this->store->current()?->settings();

        if (null === $settings) {
            return null;
        }

        $now = $this->clock->now();
        $today = $now->setTime(0, 0);
        $zone = $this->timing->zone;
        $reset = 'Réinitialisation à '.self::resetAt($now, $zone);
        $reference = $settings->exchange->reference;
        $currency = $reference->value;
        $spent = $this->log->spentSince($today, $reference)->amount();
        $daily = $settings->daily?->amount();
        $document = $settings->document;
        $answer = $document['ceilings']['answer'] ?? null;
        $rounds = (int) ($document['rounds'] ?? Settings::DEFAULT_ROUNDS);

        $detail = [
            null === $daily ? self::money($spent, $currency).' dépensés aujourd\'hui, sans limite.' : self::money($spent, $currency).' sur '.self::money($daily, $currency).' aujourd\'hui, pour toute l\'application.',
            'Le jour des limites recommence à '.self::resetAt($now, $zone).' ('.$zone->getName().'). Un appel qui dépasserait la limite ne part pas.',
        ];
        $reserve = $settings->reserve();

        if (null !== $reserve && null !== $daily) {
            $detail[] = \sprintf('Réserve : %s gardés pour %s ; les autres tâches s\'arrêtent à %s.', self::money($reserve->amount(), $currency), $this->reservedFor($document), self::money(max(0.0, $daily - $reserve->amount()), $currency));
        }

        $detail[] = 'La réserve, les plafonds par tâche et les gestes comptés se règlent dans la déclaration de l\'application ou dans le document des réglages.';

        $spending = [self::card('daily', 'Toute l\'application', null === $daily ? null : self::gauge($spent, $daily), $reset, $detail, 'daily', 'Dépense de toute l\'application, par jour')];

        foreach ($this->purposes::cases() as $purpose) {
            $ceiling = $settings->ceilingFor($purpose);

            if (null !== $ceiling) {
                $used = $this->log->spentSince($today, $reference, $purpose)->amount();
                $spending[] = self::card('purpose-'.$purpose->value, $this->names->name((string) $purpose->value), self::gauge($used, $ceiling->amount()), $reset, [self::money($used, $currency).' sur '.self::money($ceiling->amount(), $currency).' aujourd\'hui, pour cette tâche seule.']);
            }
        }

        $spending[] = self::card('answer', 'Chaque réponse', null, 'Vaut pour chaque réponse', [
            \is_int($answer) || \is_float($answer) ? 'Au plus '.self::money((float) $answer, $currency).' par réponse, tous ses appels compris.' : 'Pas de limite par réponse.',
            'Une réponse fait au plus '.$rounds.' allers-retours avec les outils de l\'assistant. Un appel qui dépasserait la limite ne part pas.',
        ], 'answer', 'Dépense d\'une réponse, tous ses appels compris', \is_int($answer) || \is_float($answer) ? 'au plus '.self::money((float) $answer, $currency) : null);

        $hourly = $settings->personHourlyCalls();
        $most = null === $hourly ? 0 : $this->mostCallsInTheLastHour($now);
        $perPerson = [
            ...$this->accountCards($settings, $now),
            self::card('person_hourly', 'Appels au modèle', null === $hourly ? null : self::gauge($most, $hourly), 'Sur la dernière heure', [
                null === $hourly ? 'Pas de limite par personne.' : \sprintf('Au plus %d appels au modèle par personne sur la dernière heure, toutes tâches confondues. La personne qui en a fait le plus : %d.', $hourly, $most),
                'Un appel refusé ne compte pas.',
            ], 'person_hourly', 'Appels au modèle, par personne et par heure'),
        ];
        $mcp = $settings->mcpCallsPerMinute();
        $perPerson[] = self::card('mcp_per_minute', 'Outils par MCP', null, 'Sur la dernière minute', [
            null === $mcp ? 'Pas de limite par personne.' : \sprintf('Au plus %d appels d\'outils par minute, pour un agent MCP qui agit au nom d\'une personne.', $mcp),
        ], 'mcp_per_minute', 'Appels d\'outils par un agent MCP, par personne et par minute', null === $mcp ? null : 'au plus '.$mcp.' par minute');

        foreach ($this->quota?->overview() ?? [] as $row) {
            $taken = [] === $row['taken'] ? 0 : max($row['taken']);
            $people = [];

            foreach ($row['taken'] as $account => $made) {
                $people[] = ('' === $account ? 'sans compte' : $account).' : '.$made;
            }

            $perPerson[] = self::card('gesture-'.$row['gesture'], $this->gestureName($row['gesture']), self::gauge($taken, $row['max']), $this->window($row['hours'], $now), [
                \sprintf('Au plus %d fois %s par personne (geste « %s »). La personne qui en a fait le plus : %d.', $row['max'], null === $row['hours'] ? 'par jour' : 'en '.$row['hours'].' heures', $row['gesture'], $taken),
                [] === $people ? 'Aucun fait.' : 'Faits : '.implode(', ', $people).'.',
            ]);
        }

        return [
            'forecast' => null === $daily ? null : self::forecast($spent, $daily, $now, 'la dépense de l\'application', $zone),
            'groups' => [['title' => 'Dépense', 'cards' => $spending], ['title' => 'Par personne', 'cards' => $perPerson]],
        ];
    }

    /**
     * Les limites qui s'appliquent à cette personne : ses appels de l'heure, sa dépense du jour et du
     * mois quand elles ont un plafond, ses gestes comptés, et la limite du jour de toute
     * l'application, qui l'arrête aussi quand elle est atteinte.
     *
     * @return array{forecast: ?string, cards: list<array<string, mixed>>}
     */
    public function of(string $account): array
    {
        $settings = $this->store->current()?->settings();

        if (null === $settings) {
            return ['forecast' => null, 'cards' => []];
        }

        $now = $this->clock->now();
        $cards = [];
        $hourly = $settings->personHourlyCalls();

        if (null !== $hourly) {
            $since = $now->modify('-1 hour');
            $made = $this->log->count(new CallQuery(since: $since, account: $account)) - $this->log->count(new CallQuery(outcome: Outcome::Refused, since: $since, account: $account));
            $cards[] = self::card('person_hourly', 'Vos demandes', self::gauge($made, $hourly), 'Sur la dernière heure');
        }

        $reference = $settings->exchange->reference;

        if (null !== $mine = $settings->accountDaily()) {
            $cards[] = self::card('account_daily', 'Votre dépense du jour', self::gauge($this->spentByPerson($now->setTime(0, 0), $reference, $account)[$account] ?? 0.0, $mine->amount()), 'Réinitialisation à '.self::resetAt($now, $this->timing->zone));
        }

        if (null !== $mine = $settings->accountMonthly()) {
            $cards[] = self::card('account_monthly', 'Votre dépense du mois', self::gauge($this->spentByPerson(self::startOfMonth($now), $reference, $account)[$account] ?? 0.0, $mine->amount()), 'Réinitialisation '.self::monthResetAt($now, $this->timing->zone));
        }

        foreach ($settings->gestureLimits() as $gesture => $limit) {
            $cards[] = self::card('gesture-'.$gesture, $this->gestureName($gesture), self::gauge($this->quota?->count($gesture, $account) ?? 0, $limit['max']), $this->window($limit['hours'], $now));
        }

        $daily = $settings->daily?->amount();
        $spent = $this->log->spentSince($now->setTime(0, 0), $settings->exchange->reference)->amount();
        $forecast = null === $daily ? null : self::forecast($spent, $daily, $now, 'l\'assistant', $this->timing->zone);

        if (null !== $daily) {
            $cards[] = self::card('daily', 'Toute l\'application', self::gauge($spent, $daily), 'Réinitialisation à '.self::resetAt($now, $this->timing->zone));
        }

        return ['forecast' => $forecast, 'cards' => $cards];
    }

    /**
     * La part prise d'une limite, de 0 à 100, et sa couleur : orange puis rouge quand elle
     * approche. Une limite nulle est toute prise.
     *
     * @return array{percent: int, tone: string}
     */
    public static function gauge(float|int $taken, float|int $limit): array
    {
        $percent = $limit <= 0 ? 100 : max(0, min(100, (int) round($taken * 100 / $limit)));

        return ['percent' => $percent, 'tone' => $percent >= self::DANGER ? 'danger' : ($percent >= self::WARNING ? 'warning' : 'accent')];
    }

    /**
     * La phrase qui prévient quand la dépense du jour, à son rythme depuis le début du jour des
     * limites, atteindra sa limite avant la réinitialisation ; nulle sinon. Les heures se disent
     * dans ce fuseau.
     */
    public static function forecast(float $spent, float $limit, \DateTimeImmutable $now, string $who, ?\DateTimeZone $zone = null): ?string
    {
        $zone ??= $now->getTimezone();

        if ($spent >= $limit && $limit > 0) {
            return 'La limite du jour est atteinte : les appels reprennent à '.self::resetAt($now, $zone).'.';
        }

        $start = $now->setTime(0, 0)->getTimestamp();
        $elapsed = $now->getTimestamp() - $start;

        if ($spent <= 0 || $limit <= 0 || $elapsed < 60) {
            return null;
        }

        $reached = $start + (int) ceil($elapsed * $limit / $spent);

        if ($reached >= $now->setTime(0, 0)->modify('+1 day')->getTimestamp()) {
            return null;
        }

        $at = $now->setTimestamp($reached)->setTimezone($zone);

        return \sprintf('Attention : à ce rythme, %s atteindra la limite du jour vers %s, avant la réinitialisation à %s.', $who, self::time($at), self::resetAt($now, $zone));
    }

    /**
     * L'heure, dans ce fuseau, où le jour des limites recommence : « minuit », ou « 1 h 00 » quand
     * l'horloge du paquet n'est pas dans le fuseau de l'application.
     */
    public static function resetAt(\DateTimeImmutable $now, \DateTimeZone $zone): string
    {
        $next = $now->setTime(0, 0)->modify('+1 day')->setTimezone($zone);

        return '0' === $next->format('G') && '00' === $next->format('i') ? 'minuit' : self::time($next);
    }

    /**
     * Le jour et l'heure, dans ce fuseau, où le mois des limites recommence : « le 1er à minuit ».
     */
    public static function monthResetAt(\DateTimeImmutable $now, \DateTimeZone $zone): string
    {
        $next = self::startOfMonth($now)->modify('+1 month')->setTimezone($zone);
        $day = $next->format('j');

        return 'le '.('1' === $day ? '1er' : $day).' à '.('00:00' === $next->format('H:i') ? 'minuit' : self::time($next));
    }

    private static function startOfMonth(\DateTimeImmutable $now): \DateTimeImmutable
    {
        return $now->setTime(0, 0)->modify('first day of this month');
    }

    /**
     * Les cartes de la dépense d'une personne : par jour quand un plafond la borne, et par mois, avec
     * ce que chacun a pris.
     *
     * @return list<array<string, mixed>>
     */
    private function accountCards(Settings $settings, \DateTimeImmutable $now): array
    {
        $reference = $settings->exchange->reference;
        $currency = $reference->value;
        $cards = [];

        if (null !== $daily = $settings->accountDaily()) {
            $spent = $this->spentByPerson($now->setTime(0, 0), $reference);
            $cards[] = self::card('account_daily', 'Dépense du jour', self::gauge([] === $spent ? 0 : max($spent), $daily->amount()), 'Réinitialisation à '.self::resetAt($now, $this->timing->zone), [
                \sprintf('Au plus %s par personne et par jour, toutes tâches confondues.', self::money($daily->amount(), $currency)),
                self::shares($spent, $currency),
            ], null, 'Dépense d\'une personne, par jour');
        }

        $monthly = $settings->accountMonthly();
        $spent = $this->spentByPerson(self::startOfMonth($now), $reference);
        $cards[] = self::card('account_monthly', 'Dépense du mois', null === $monthly ? null : self::gauge([] === $spent ? 0 : max($spent), $monthly->amount()), 'Réinitialisation '.self::monthResetAt($now, $this->timing->zone), [
            null === $monthly ? 'Pas de limite par personne et par mois.' : \sprintf('Au plus %s par personne et par mois, toutes tâches confondues. La barre montre la personne qui a le plus dépensé.', self::money($monthly->amount(), $currency)),
            'Depuis le début du mois. '.self::shares($spent, $currency),
        ], 'account_monthly', 'Dépense d\'une personne, par mois');

        return $cards;
    }

    /**
     * Ce que chaque personne a dépensé depuis ce moment, la plus grosse dépense d'abord ; les appels
     * sans compte n'y sont pas.
     *
     * @return array<string, float>
     */
    private function spentByPerson(\DateTimeImmutable $since, Currency $reference, ?string $account = null): array
    {
        $spent = [];

        foreach ($this->log->breakdown(new CallQuery(since: $since, account: $account), CallGrouping::Account) as $group) {
            if ('' !== $group->key && $group->spent->currency === $reference) {
                $spent[$group->key] = $group->spent->amount();
            }
        }

        return $spent;
    }

    /**
     * @param array<string, float> $spent
     */
    private static function shares(array $spent, string $currency): string
    {
        $people = [];

        foreach (\array_slice($spent, 0, self::PEOPLE, true) as $account => $amount) {
            $people[] = $account.' : '.self::money($amount, $currency);
        }

        $others = \count($spent) - \count($people);

        return [] === $people ? 'Aucune dépense.' : 'Dépensé : '.implode(', ', $people).($others > 0 ? \sprintf(', et %d autre%s.', $others, $others > 1 ? 's' : '') : '.');
    }

    /**
     * @param array{percent: int, tone: string}|null $gauge
     * @param list<string>                           $detail
     *
     * @return array<string, mixed>
     */
    private static function card(string $key, string $name, ?array $gauge, string $reset, array $detail = [], ?string $field = null, ?string $title = null, ?string $value = null): array
    {
        return [
            'key' => $key,
            'name' => $name,
            'gauge' => $gauge,
            'used' => null === $gauge ? ($value ?? 'pas de limite') : $gauge['percent'].' % utilisés',
            'reset' => $reset,
            'detail' => $detail,
            'field' => $field,
            'title' => $title ?? $name,
        ];
    }

    private function window(?int $hours, \DateTimeImmutable $now): string
    {
        return null === $hours ? 'Réinitialisation à '.self::resetAt($now, $this->timing->zone) : \sprintf('Sur les dernières %d h', $hours);
    }

    private static function time(\DateTimeImmutable $at): string
    {
        return \sprintf('%d h %02d', (int) $at->format('G'), (int) $at->format('i'));
    }

    private static function money(float $amount, string $currency): string
    {
        return number_format($amount, 2, ',', ' ').' '.$currency;
    }

    /**
     * Le plus d'appels au modèle qu'une même personne a faits sur la dernière heure, sans ceux qui
     * ont été refusés.
     */
    private function mostCallsInTheLastHour(\DateTimeImmutable $now): int
    {
        $since = $now->modify('-1 hour');
        $made = [];

        foreach ($this->log->breakdown(new CallQuery(since: $since), CallGrouping::Account) as $group) {
            $made[$group->key] = $group->calls;
        }

        foreach ($this->log->breakdown(new CallQuery(outcome: Outcome::Refused, since: $since), CallGrouping::Account) as $group) {
            $made[$group->key] = ($made[$group->key] ?? 0) - $group->calls;
        }

        unset($made['']);

        return [] === $made ? 0 : max(0, max($made));
    }

    /**
     * @param array<string, mixed> $document
     */
    private function reservedFor(array $document): string
    {
        $names = [];

        foreach (\is_array($document['ceilings']['reserve']['purposes'] ?? null) ? $document['ceilings']['reserve']['purposes'] : [] as $value) {
            $names[] = $this->names->name((string) $value);
        }

        foreach (\is_array($document['ceilings']['reserve']['stages'] ?? null) ? $document['ceilings']['reserve']['stages'] : [] as $value => $stages) {
            foreach (\is_array($stages) ? $stages : [] as $stage) {
                $names[] = $this->names->stage((string) $value, (string) $stage);
            }
        }

        return [] === $names ? 'aucune tâche' : implode(', ', $names);
    }

    /**
     * Le nom lisible d'un geste compté : celui que l'application lui donne, sinon celui de l'outil
     * qui le porte, sinon celui du paquet. Un nom qui est déjà une phrase se montre tel quel.
     */
    private function gestureName(string $gesture): string
    {
        if (isset($this->gestureNames[$gesture])) {
            return $this->gestureNames[$gesture];
        }

        foreach ($this->toolbox?->getTools() ?? [] as $tool) {
            if ($tool->getName() === $gesture) {
                $class = $tool->getReference()->getClass();

                if (is_subclass_of($class, Labeled::class)) {
                    return $class::label();
                }

                break;
            }
        }

        return self::GESTURES[$gesture] ?? (str_contains($gesture, ' ') ? $gesture : ucfirst(str_replace(['_', '-'], ' ', $gesture)));
    }
}
