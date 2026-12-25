<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Agent\Wake;

use ArnaudMoncondhuy\Synapse\ActsForAccount;
use ArnaudMoncondhuy\Synapse\Agent\Assistant;
use ArnaudMoncondhuy\Synapse\Brief;
use ArnaudMoncondhuy\Synapse\CallContext;
use ArnaudMoncondhuy\Synapse\CeilingReached;
use ArnaudMoncondhuy\Synapse\Feature;
use ArnaudMoncondhuy\Synapse\Features;
use ArnaudMoncondhuy\Synapse\Initiative;
use ArnaudMoncondhuy\Synapse\InitiativeOutcome;
use ArnaudMoncondhuy\Synapse\Initiatives;
use ArnaudMoncondhuy\Synapse\Wake;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\Component\Uid\Uuid;

/**
 * Fait passer les réveils dont c'est l'heure : pour chaque personne, l'assistant regarde ce que
 * le réveil lui montre, avec les droits qu'elle prête et seulement pour lire, puis lui écrit ou se
 * tait. Chaque passage s'inscrit au journal des initiatives, même quand rien ne part au modèle.
 */
final readonly class Waker
{
    /** Ce que répond l'assistant quand rien ne mérite d'être dit, suivi de sa raison. */
    public const string SILENCE = '[rien]';

    public const string RULE = <<<'TXT'
        Tu travailles seul, sans que la personne t'ait rien demandé, et tu ne peux que lire. Si rien de ce que tu vois ne mérite de la déranger, réponds seulement « [rien] » suivi, sur la même ligne, de la raison en quelques mots. Sinon, écris-lui directement ce qu'elle doit savoir, en peu de mots.
        TXT;

    /**
     * @param iterable<Wake> $wakes
     */
    public function __construct(
        private Assistant $assistant,
        private Initiatives $journal,
        private ClockInterface $clock,
        private iterable $wakes,
        private ?Features $features = null,
        private ?LoggerInterface $logger = null,
        private ?ActsForAccount $acting = null,
        private Brief $brief = new Brief(),
    ) {
    }

    /**
     * @return list<string> les noms des réveils de l'application
     */
    public function names(): array
    {
        $names = [];

        foreach ($this->wakes as $wake) {
            $names[] = $wake->name();
        }

        return $names;
    }

    /**
     * Fait passer les réveils dont c'est l'heure.
     *
     * @param string|null $only  le seul réveil à faire passer
     * @param bool        $force sans attendre son heure
     *
     * @return list<Initiative> les passages de ce coup-ci
     */
    public function run(?string $only = null, bool $force = false): array
    {
        $done = [];

        foreach ($this->wakes as $wake) {
            if (null !== $only && $wake->name() !== $only) {
                continue;
            }

            foreach ($wake->accounts() as $account) {
                $now = $this->clock->now();

                if (false === $this->features?->enabled(Feature::Wakes, $account)) {
                    continue;
                }

                if (!$force && !$wake->due($account, $now, $this->journal->lastOf($wake->name(), $account))) {
                    continue;
                }

                $initiative = null === $this->acting ? $this->pass($wake, $account, $now) : $this->acting->run($account, fn (): Initiative => $this->pass($wake, $account, $now));
                $this->journal->add($initiative);
                $done[] = $initiative;
            }
        }

        return $done;
    }

    private function pass(Wake $wake, string $account, \DateTimeImmutable $now): Initiative
    {
        $id = Uuid::v7()->toRfc4122();

        try {
            $brief = $wake->brief($account, $now);
        } catch (\Throwable $failure) {
            return $this->failed($id, $wake, $account, $now, null, 'ce qu\'il regarde n\'a pas pu se lire', $failure);
        }

        if (null === $brief || '' === trim($brief)) {
            return new Initiative($id, $wake->name(), $account, $now, InitiativeOutcome::Nothing);
        }

        $run = Uuid::v7()->toRfc4122();
        $rule = $this->brief->own('Consigne du réveil', self::RULE);
        $instructions = '' === trim($wake->instructions()) ? $rule : $wake->instructions()."\n\n".$rule;

        try {
            $text = trim($this->assistant->answer(
                $wake->purpose(),
                new MessageBag(Message::forSystem($instructions), Message::ofUser($brief)),
                new CallContext(account: $account, run: $run, background: true),
            )->text());
        } catch (CeilingReached $ceiling) {
            return new Initiative($id, $wake->name(), $account, $now, InitiativeOutcome::Braked, reason: self::short($ceiling->getMessage()), run: $run);
        } catch (\Throwable $failure) {
            return $this->failed($id, $wake, $account, $now, $run, 'l\'assistant n\'a pas répondu', $failure);
        }

        if ('' === $text || str_starts_with(mb_strtolower($text), self::SILENCE)) {
            $reason = trim(mb_substr($text, mb_strlen(self::SILENCE)), " \t\n:—-.");

            return new Initiative($id, $wake->name(), $account, $now, InitiativeOutcome::Silent, reason: '' === $reason ? null : self::short($reason), run: $run);
        }

        $initiative = new Initiative($id, $wake->name(), $account, $now, InitiativeOutcome::Spoke, said: $text, run: $run);

        try {
            $wake->deliver($account, $text, $initiative);
        } catch (\Throwable $failure) {
            return $this->failed($id, $wake, $account, $now, $run, 'ce qu\'il avait à dire n\'a pas pu être remis', $failure);
        }

        return $initiative;
    }

    private function failed(string $id, Wake $wake, string $account, \DateTimeImmutable $now, ?string $run, string $reason, \Throwable $failure): Initiative
    {
        $this->logger?->error('Un réveil a échoué.', ['wake' => $wake->name(), 'account' => $account, 'exception' => $failure]);

        return new Initiative($id, $wake->name(), $account, $now, InitiativeOutcome::Failed, reason: $reason, run: $run);
    }

    private static function short(string $text): string
    {
        return mb_substr($text, 0, Initiative::REASON_LENGTH);
    }
}
