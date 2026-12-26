<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Memory;

use ArnaudMoncondhuy\Synapse\Evidence;
use ArnaudMoncondhuy\Synapse\EvidenceKinds;
use ArnaudMoncondhuy\Synapse\EvidenceReference;
use ArnaudMoncondhuy\Synapse\EvidenceResolver;
use ArnaudMoncondhuy\Synapse\Fact;
use ArnaudMoncondhuy\Synapse\FactCertainty;
use ArnaudMoncondhuy\Synapse\FactOrigin;
use ArnaudMoncondhuy\Synapse\FactRefused;
use ArnaudMoncondhuy\Synapse\Facts;
use ArnaudMoncondhuy\Synapse\FactStatus;
use ArnaudMoncondhuy\Synapse\Gateway\GestureQuota;
use ArnaudMoncondhuy\Synapse\MemoryScope;
use ArnaudMoncondhuy\Synapse\Reliability;
use ArnaudMoncondhuy\Synapse\SecretMask;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Applique le verdict d'une relecture des faits d'un compte, sous ses règles et ses bornes : le
 * modèle propose, le code décide. Chaque décision vise un fait par son identifiant, relu dans le
 * magasin : la liste a pu bouger, et la personne confirmer ou corriger un fait, pendant l'appel.
 *
 * - L'assistant revoit et retire librement ce qu'il a retenu seul ; un fait que la personne a écrit
 *   ou confirmé, il peut seulement le réécrire ou le réunir à d'autres, sans en perdre ses mots,
 *   jamais le retirer, et jamais sur ce qu'il disait avant qu'elle le change pendant la relecture.
 * - Un fait écarté par la personne ne revient pas ; un fait ne se retient pas deux fois.
 * - Chaque preuve citée se revérifie à sa source ({@see EvidenceResolver}) ; le modèle ne fait pas
 *   parler la personne (ses mots, `said` et `accepted`, ne s'écrivent que par le code).
 * - Un fait n'est sûr que sur la parole de la personne ; une phrase neuve n'hérite pas d'une
 *   certitude « sûr ».
 * - Une phrase qui touche à un secret ne réécrit pas un fait de la personne : le modèle ne lit les
 *   faits que masqués, et sa phrase perdrait le secret ou le recopierait.
 * - Des faits qui se recouvrent se réunissent (deux à {@see RevisionBounds::$merged}) ; une réunion
 *   que la personne a écartée ne se refait pas, une réunion qui perdrait une preuve ne se fait pas.
 * - Bornes : {@see RevisionBounds}, et les faits de la personne réécrits ou réunis comptés par jour
 *   comme un geste borné ({@see RevisionBounds::PERSON_CHANGES}).
 */
final readonly class FactRevision
{
    /** Le raisonnement d'une réunion qui n'en dit pas. */
    public const string MERGED_REASONING = 'Réunion de faits qui se recouvraient.';

    /** La raison de la fermeture d'un fait fondu dans un autre, quand la réunion n'en dit pas. */
    public const string MERGED_WHY = 'Fondu dans un fait qui le recouvre.';

    public function __construct(
        private Facts $facts,
        private EvidenceKinds $kinds,
        private ClockInterface $clock,
        private ?EvidenceResolver $resolver = null,
        private ?GestureQuota $quota = null,
        private RevisionBounds $bounds = new RevisionBounds(),
    ) {
    }

    /**
     * @param array<string, string> $read la phrase de chaque fait telle que le modèle l'a lue, par identifiant
     */
    public function apply(string $account, RevisionVerdict $verdict, array $read): RevisionOutcome
    {
        $run = new RevisionRun();
        $now = $this->clock->now();
        $read = array_change_key_case($read);

        foreach ($verdict->merges as $merge) {
            if ($run->changes >= $this->bounds->changes) {
                $run->refused[] = \sprintf('Une réunion de trop : une relecture change %d faits au plus.', $this->bounds->changes);
                break;
            }

            $group = $this->mergeable($account, $merge, $run, $read);

            if (\is_string($group)) {
                $run->refused[] = $group;
                continue;
            }

            $this->merge($account, $group, $merge, $run, $now);
        }

        foreach ($verdict->changes as $change) {
            if ($run->changes >= $this->bounds->changes) {
                $run->refused[] = \sprintf('Un changement de trop : une relecture change %d faits au plus.', $this->bounds->changes);
                break;
            }

            $this->change($account, $change, $run, $read, $now);
        }

        foreach ($verdict->retains as $new) {
            if (\count($run->retained) >= $this->bounds->retained) {
                $run->refused[] = \sprintf('Un fait neuf de trop : une relecture en retient %d au plus.', $this->bounds->retained);
                break;
            }

            $this->retain($account, $new, $run, $now);
        }

        // Ranger un fait sous son sujet ne change pas ce qu'il dit : cela ne compte pas dans les changements.
        foreach ($verdict->filings as $filing) {
            $fact = $this->facts->get($filing->id);
            $topic = trim($filing->topic);

            if (null !== $fact && !$fact->isClosed() && $fact->belongsTo($account) && FactStatus::Rejected !== $fact->status
                && '' !== $topic && mb_strlen($topic) <= Fact::MAX_TOPIC && $topic !== $fact->topic) {
                $filed = $fact->filed($topic);
                $this->facts->save($filed);
                $run->filed[] = $filed;
            }
        }

        return new RevisionOutcome($run->retained, $run->revised, $run->closed, $run->merges, $run->filed, $run->refused);
    }

    /**
     * @param array<string, string> $read
     */
    private function change(string $account, ReviseFact|CloseFact $change, RevisionRun $run, array $read, \DateTimeImmutable $now): void
    {
        $fact = $this->facts->get($change->id);

        if (null === $fact || $fact->isClosed() || !$fact->belongsTo($account) || isset($run->merged[$fact->id])) {
            $run->refused[] = \sprintf('Le fait %s n\'est plus là, ou vient d\'être réuni.', $change->id);

            return;
        }

        if (!$fact->revisableByAssistant()) {
            if ($change instanceof CloseFact) {
                $run->refused[] = \sprintf('Le fait %s est fixé ou écarté par la personne : il ne se retire pas.', $fact->id);

                return;
            }

            $this->reword($account, $fact, $change, $run, $read, $now);

            return;
        }

        if ($change instanceof CloseFact) {
            $closed = $fact->closed('' === trim($change->why) ? 'Retiré à la relecture.' : $change->why, $now);
            $this->facts->save($closed);
            $run->closed[] = $closed;
            ++$run->changes;

            return;
        }

        $statement = self::sentence($change->statement, Fact::MAX_STATEMENT) ?? $fact->statement;
        $reasoning = self::sentence($change->reasoning, Fact::MAX_REASONING) ?? $fact->reasoning;
        $same = $this->facts->saying($statement, $fact->account, $fact->subject);

        if (null !== $same && $same->id !== $fact->id) {
            $run->refused[] = \sprintf('Le fait %s redirait le fait %s.', $fact->id, $same->id);

            return;
        }

        $evidence = $this->joined($fact->shown(), $this->resolved($account, $change->proofs, $run));

        if ([] === $evidence) {
            $run->refused[] = \sprintf('Le fait %s n\'aurait plus de preuve.', $fact->id);

            return;
        }

        $certainty = self::level($change->certainty ?? $fact->certainty, $evidence);

        // Un énoncé nouveau n'hérite pas de la certitude des anciennes preuves.
        if ($statement !== $fact->statement && FactCertainty::Sure === $certainty) {
            $certainty = FactCertainty::Probable;
        }

        $after = $fact->revised($statement, $reasoning, $certainty, $evidence, $now);
        $after = null === self::topic($change->topic) ? $after : $after->filed(self::topic($change->topic));
        $this->facts->save($after);
        $run->revised[] = ['before' => $fact, 'after' => $after];
        ++$run->changes;
    }

    /**
     * Un fait que la personne a écrit ou confirmé se réécrit sans changer de sens, ou voit seulement
     * son raisonnement devenu faux corrigé, sans toucher à sa phrase.
     *
     * @param array<string, string> $read
     */
    private function reword(string $account, Fact $fact, ReviseFact $change, RevisionRun $run, array $read, \DateTimeImmutable $now): void
    {
        $statement = self::sentence($change->statement, Fact::MAX_STATEMENT) ?? $fact->statement;
        $reasoning = self::sentence($change->reasoning, Fact::MAX_REASONING);
        $unchanged = ($read[$fact->id] ?? null) === $fact->statement;

        if (!$fact->fixedByPerson()) {
            $run->refused[] = \sprintf('Le fait %s est écarté par la personne : il ne se revoit pas.', $fact->id);

            return;
        }

        if (!$unchanged) {
            $run->refused[] = \sprintf('Le fait %s a changé pendant la relecture : il ne se réécrit pas sur ce qu\'il disait avant.', $fact->id);

            return;
        }

        if ($statement === $fact->statement) {
            if (null === $reasoning || $reasoning === $fact->reasoning || self::touchesSecret($reasoning, [$fact])) {
                $run->refused[] = \sprintf('Rien à réécrire dans le fait %s.', $fact->id);

                return;
            }

            if (!$this->spend($account, 1)) {
                $run->refused[] = 'Les faits de la personne ont été assez réécrits pour aujourd\'hui.';

                return;
            }

            $after = $fact->reexplained($reasoning, $now);
            $this->facts->save($after);
            $run->revised[] = ['before' => $fact, 'after' => $after];
            ++$run->changes;

            return;
        }

        if (self::touchesSecret($statement, [$fact])) {
            $run->refused[] = \sprintf('Le fait %s touche à un secret : il ne se réécrit pas.', $fact->id);

            return;
        }

        $same = $this->facts->saying($statement, $fact->account, $fact->subject);

        if (null !== $same && $same->id !== $fact->id) {
            $run->refused[] = \sprintf('Le fait %s redirait le fait %s.', $fact->id, $same->id);

            return;
        }

        $evidence = [...$fact->shown(), ...array_values(array_filter($this->resolved($account, $change->proofs, $run), static fn (Evidence $proof): bool => [] === array_filter($fact->shown(), static fn (Evidence $known): bool => $known->sameAs($proof) || (null !== $proof->source && $known->kind === $proof->kind && $known->source === $proof->source))))];

        if (self::counted($evidence) > Fact::MAX_EVIDENCE) {
            $run->refused[] = \sprintf('Le fait %s aurait trop de preuves.', $fact->id);

            return;
        }

        if (!$this->spend($account, 1)) {
            $run->refused[] = 'Les faits de la personne ont été assez réécrits pour aujourd\'hui.';

            return;
        }

        $after = $fact->reworded($statement, $evidence, $now);
        $after = null === self::topic($change->topic) ? $after : $after->filed(self::topic($change->topic));
        $this->facts->save($after);
        $run->revised[] = ['before' => $fact, 'after' => $after];
        ++$run->changes;
    }

    private function retain(string $account, RetainFact $new, RevisionRun $run, \DateTimeImmutable $now): void
    {
        $statement = self::sentence($new->statement, Fact::MAX_STATEMENT);
        $reasoning = self::sentence($new->reasoning, Fact::MAX_REASONING);

        if (null === $statement || null === $reasoning) {
            $run->refused[] = 'Un fait neuf dit sa phrase et son raisonnement.';

            return;
        }

        $same = $this->facts->saying($statement, $account);

        if (null !== $same) {
            $run->refused[] = FactStatus::Rejected === $same->status
                ? \sprintf('La personne a écarté « %s » : il ne revient pas.', $statement)
                : \sprintf('« %s » est déjà retenu (%s).', $statement, $same->id);

            return;
        }

        $evidence = \array_slice($this->joined([], $this->resolved($account, $new->proofs, $run)), 0, Fact::MAX_EVIDENCE);

        if ([] === $evidence) {
            $run->refused[] = \sprintf('« %s » n\'a aucune preuve qui tienne.', $statement);

            return;
        }

        $fact = Fact::retained(
            Uuid::v7()->toRfc4122(),
            MemoryScope::Person,
            $account,
            null,
            $account,
            $statement,
            $reasoning,
            self::level($new->certainty, $evidence),
            $evidence,
            FactOrigin::Assistant,
            $now,
            self::topic($new->topic),
        );
        $this->facts->save($fact);
        $run->retained[] = $fact;
    }

    /**
     * Les faits d'une réunion, s'ils peuvent se réunir : deux au moins, tous différents, encore là,
     * à ce compte, de la même portée et du même sujet, aucun écarté par la personne, changé pendant l'appel ni déjà réuni dans cette
     * relecture, et pas une réunion qu'elle a déjà écartée.
     *
     * @param array<string, string> $read
     *
     * @return non-empty-list<Fact>|string les faits, ou la raison du refus
     */
    private function mergeable(string $account, MergeFacts $merge, RevisionRun $run, array $read): array|string
    {
        $ids = array_values(array_unique(array_map(strtolower(...), $merge->ids)));

        if (\count($ids) < 2 || \count($ids) > $this->bounds->merged) {
            return \sprintf('Une réunion réunit de 2 à %d faits.', $this->bounds->merged);
        }

        $group = [];

        foreach ($ids as $id) {
            $fact = $this->facts->get($id);

            if (null === $fact || $fact->isClosed() || !$fact->belongsTo($account) || FactStatus::Rejected === $fact->status || isset($run->merged[$fact->id])
                || ($read[$fact->id] ?? null) !== $fact->statement) {
                return \sprintf('Le fait %s ne peut pas se réunir : il n\'est plus là, il est écarté, déjà réuni, ou il a changé pendant la relecture.', $id);
            }

            $group[] = $fact;

            if ([$fact->scope, $fact->account, $fact->subject] !== [$group[0]->scope, $group[0]->account, $group[0]->subject]) {
                return 'Une note pour la personne et une note pour un sujet, ou les notes de deux sujets, ne se réunissent pas : d\'autres comptes ne liraient pas les mêmes.';
            }
        }

        sort($ids);

        foreach ($this->facts->ofAccount($account) as $proposal) {
            $proposed = $proposal->replaces;
            sort($proposed);

            if ([] !== $proposed && FactStatus::Rejected === $proposal->status && $proposed === $ids) {
                return 'La personne a déjà écarté cette réunion.';
            }
        }

        return $group;
    }

    /**
     * Réunit des faits qui se recouvrent. Sans fait fixé par la personne, le plus ancien prend la
     * phrase commune et les preuves de tous, et une phrase neuve n'hérite pas d'une certitude
     * « sûr ». Dès qu'un fait qu'elle a écrit ou confirmé est du groupe, c'est le plus ancien de
     * ceux-là qui reste : il prend la phrase commune et reste le sien, confirmé seulement si tous
     * les siens l'étaient, et les mots qu'elle avait écrits restent parmi ses preuves. Les autres se
     * ferment, fondus dans lui.
     *
     * @param non-empty-list<Fact> $group
     */
    private function merge(string $account, array $group, MergeFacts $merge, RevisionRun $run, \DateTimeImmutable $now): void
    {
        $statement = self::sentence($merge->statement, Fact::MAX_STATEMENT);

        if (null === $statement || \count($group) - 1 > $this->bounds->changes - $run->changes) {
            $run->refused[] = 'Une réunion sans phrase, ou qui dépasserait les changements permis.';

            return;
        }

        $same = $this->facts->saying($statement, $account);

        if (null !== $same && [] === array_filter($group, static fn (Fact $fact): bool => $fact->id === $same->id)) {
            $run->refused[] = \sprintf('La réunion redirait le fait %s.', $same->id);

            return;
        }

        $fixed = array_values(array_filter($group, static fn (Fact $fact): bool => $fact->fixedByPerson()));

        if ([] !== $fixed && (self::touchesSecret($statement, $group) || !$this->canSpend($account, \count($fixed)))) {
            $run->refused[] = 'La réunion touche à un secret, ou les faits de la personne ont été assez réécrits pour aujourd\'hui.';

            return;
        }

        $oldest = [] === $fixed ? $group : $fixed;
        usort($oldest, static fn (Fact $a, Fact $b): int => [$a->createdAt, $a->id] <=> [$b->createdAt, $b->id]);
        $kept = $oldest[0];

        $evidence = [];

        foreach ($group as $fact) {
            foreach ($fact->shown() as $proof) {
                $evidence = self::added($evidence, $proof);
            }
        }

        // Une réunion qui ferait perdre une preuve ne se fait pas : une source devenue secrète doit
        // toujours écarter le fait qui la redit.
        if ([] === $evidence || self::counted($evidence) > Fact::MAX_EVIDENCE) {
            $run->refused[] = 'La réunion perdrait des preuves.';

            return;
        }

        $reasoning = self::sentence($merge->reasoning, Fact::MAX_REASONING) ?? self::MERGED_REASONING;

        if ([] !== $fixed) {
            $this->spend($account, \count($fixed));

            // Les mots de la personne ne se perdent pas : ceux de chaque fait qu'elle avait écrit ou confirmé et qui part.
            foreach ($group as $fact) {
                if ($fact !== $kept && $fact->fixedByPerson() && $fact->statement !== $statement
                    && [] === array_filter($fact->shown(), static fn (Evidence $proof): bool => EvidenceKinds::SAID === $proof->kind)) {
                    $evidence = self::added($evidence, Evidence::said($fact->statement));
                }
            }

            $after = $kept->reworded($statement, $evidence, $now, $reasoning);

            // Le service relié ne garde la main que si tous ces faits venaient de lui.
            if ([] !== array_filter($fixed, static fn (Fact $fact): bool => null === $kept->heldBy || $fact->heldBy !== $kept->heldBy)) {
                $after = $after->released();
            }

            // Confirmée seulement si tous ses faits l'étaient : un texte jamais confirmé ne devient pas
            // sûr en se fondant dans un fait confirmé.
            if ([] === array_filter($fixed, static fn (Fact $fact): bool => FactStatus::Confirmed !== $fact->status)) {
                $after = $after->confirmed($now);
            } elseif (FactStatus::Confirmed === $after->status) {
                $after = $after->restored($now)->claimed();
            }
        } else {
            $certainty = FactCertainty::Sure;

            foreach ($group as $fact) {
                if ($fact->certainty->weight() < $certainty->weight()) {
                    $certainty = $fact->certainty;
                }
            }

            if (FactCertainty::Sure === $certainty && [] === array_filter($group, static fn (Fact $fact): bool => $fact->statement === $statement)) {
                $certainty = FactCertainty::Probable;
            }

            $after = $kept->revised($statement, $reasoning, $certainty, $evidence, $now);
        }

        $topics = array_values(array_filter(array_map(static fn (Fact $fact): ?string => $fact->topic, [$kept, ...$group])));
        $topic = self::topic($merge->topic) ?? $topics[0] ?? null;
        $after = null === $topic ? $after : $after->filed($topic);
        $this->facts->save($after);

        $why = '' === trim($merge->why) ? self::MERGED_WHY : $merge->why;
        $gone = [];

        foreach ($group as $fact) {
            if ($fact !== $kept) {
                $closed = $fact->closed($why, $now, $kept->id);
                $this->facts->save($closed);
                $gone[] = $closed;
            }

            $run->merged[$fact->id] = true;
        }

        $run->merges[] = ['kept' => $after, 'gone' => $gone];
        $run->changes += \count($gone);
    }

    /**
     * Les preuves que des références désignent, revérifiées à leur source ; ce qui ne tient pas
     * s'écarte.
     *
     * @param list<EvidenceReference> $references
     *
     * @return list<Evidence>
     */
    private function resolved(string $account, array $references, RevisionRun $run): array
    {
        $proofs = [];

        foreach ($references as $reference) {
            // Le modèle ne fait pas parler la personne : ses mots ne s'écrivent que par le code.
            if (\in_array($reference->kind, [EvidenceKinds::SAID, EvidenceKinds::ACCEPTED], true)) {
                $run->refused[] = 'Une preuve « mots de la personne » ne se cite pas : seul le code les écrit.';
                continue;
            }

            try {
                $proof = null === $this->resolver ? $this->plain($reference) : $this->resolver->resolve($account, $reference);
            } catch (FactRefused $refusal) {
                $run->refused[] = $refusal->getMessage();
                continue;
            }

            if (null === $proof) {
                $run->refused[] = \sprintf('Une preuve « %s » ne tient plus à sa source.', $reference->kind);
                continue;
            }

            $proofs = self::added($proofs, $proof);
        }

        return $proofs;
    }

    /**
     * Sans résolveur, seule une preuve qui ne désigne pas de source (ou une page, par son adresse)
     * se prend telle que citée : une source ne se vérifie pas sans l'application.
     */
    private function plain(EvidenceReference $reference): ?Evidence
    {
        $kind = $this->kinds->find($reference->kind);

        if (null === $kind || ($kind->needsSource && EvidenceKinds::WEB !== $kind->name)) {
            return null;
        }

        return $this->kinds->proof($reference->kind, (string) $reference->text, $reference->source);
    }

    /**
     * Les preuves d'un fait, et les nouvelles qu'il n'a pas, sans dépasser le plus permis.
     *
     * @param list<Evidence> $known
     * @param list<Evidence> $new
     *
     * @return list<Evidence>
     */
    private function joined(array $known, array $new): array
    {
        $evidence = $known;

        foreach ($new as $proof) {
            if (self::counted($evidence) >= Fact::MAX_EVIDENCE) {
                break;
            }

            $evidence = self::added($evidence, $proof);
        }

        return $evidence;
    }

    /**
     * @param list<Evidence> $evidence
     *
     * @return list<Evidence>
     */
    private static function added(array $evidence, Evidence $proof): array
    {
        foreach ($evidence as $known) {
            if ($known->sameAs($proof) || (null !== $proof->source && $known->kind === $proof->kind && $known->source === $proof->source)) {
                return $evidence;
            }
        }

        $evidence[] = $proof;

        return $evidence;
    }

    /**
     * Les preuves qui comptent dans le plus permis : les mots de la personne n'y comptent pas.
     *
     * @param list<Evidence> $evidence
     */
    private static function counted(array $evidence): int
    {
        return \count(array_filter($evidence, static fn (Evidence $proof): bool => EvidenceKinds::SAID !== $proof->kind));
    }

    /**
     * Sûr seulement sur la parole de la personne : une note peut se tromper, ou être piégée.
     *
     * @param list<Evidence> $evidence
     */
    private static function level(FactCertainty $certainty, array $evidence): FactCertainty
    {
        return FactCertainty::Sure === $certainty && Reliability::Person !== Reliability::of($evidence) ? FactCertainty::Probable : $certainty;
    }

    /**
     * @param list<Fact> $facts
     */
    private static function touchesSecret(string $statement, array $facts): bool
    {
        return str_contains($statement, SecretMask::MASK) || SecretMask::contains($statement)
            || [] !== array_filter($facts, static fn (Fact $fact): bool => SecretMask::contains($fact->statement));
    }

    private function canSpend(string $account, int $facts): bool
    {
        $left = $this->quota?->left(RevisionBounds::PERSON_CHANGES, $account);

        return null === $left || $left >= $facts;
    }

    private function spend(string $account, int $facts): bool
    {
        if (!$this->canSpend($account, $facts)) {
            return false;
        }

        for ($i = 0; $i < $facts; ++$i) {
            $this->quota?->record(RevisionBounds::PERSON_CHANGES, $account);
        }

        return true;
    }

    private static function sentence(?string $text, int $max): ?string
    {
        $text = null === $text ? '' : trim($text);

        return '' === $text || mb_strlen($text) > $max ? null : $text;
    }

    private static function topic(?string $topic): ?string
    {
        return self::sentence($topic, Fact::MAX_TOPIC);
    }
}
