<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Agent\Trial;

use ArnaudMoncondhuy\Synapse\Agent\Assistant;
use ArnaudMoncondhuy\Synapse\Agent\PendingGesture;
use ArnaudMoncondhuy\Synapse\Brief;
use ArnaudMoncondhuy\Synapse\CallContext;
use ArnaudMoncondhuy\Synapse\CallLog;
use ArnaudMoncondhuy\Synapse\CeilingReached;
use ArnaudMoncondhuy\Synapse\Currency;
use ArnaudMoncondhuy\Synapse\Money;
use ArnaudMoncondhuy\Synapse\SettingsStore;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\Component\Uid\Uuid;

/**
 * Le banc d'essai : chaque cas joué par l'assistant, avec les outils de l'application, en
 * répétition — un outil qui laisserait une trace n'est pas exécuté, il reste en attente d'accord et
 * se compte comme appelé. Chaque passage s'écrit au journal des appels, avec son coût.
 */
final readonly class Bench
{
    public function __construct(
        private Assistant $assistant,
        private CallLog $log,
        private SettingsStore $settings,
        private ?Judge $judge = null,
        private Brief $brief = new Brief(),
    ) {
    }

    /**
     * @param list<TrialCase> $cases
     * @param list<?string>   $models les modèles des réglages à comparer ; nul pour celui de l'usage
     *
     * @return list<TrialRun>
     */
    public function play(array $cases, array $models = [null]): array
    {
        $runs = [];

        foreach ($cases as $case) {
            foreach ($models as $model) {
                $runs[] = $this->once($case, $model);
            }
        }

        return $runs;
    }

    private function once(TrialCase $case, ?string $model): TrialRun
    {
        $currency = $this->settings->current()?->settings()->exchange->reference ?? Currency::Usd;
        $context = new CallContext(subject: $case->subject, run: Uuid::v7()->toRfc4122(), model: $model, rehearsal: true);
        $messages = '' === trim($case->instructions)
            ? new MessageBag(Message::ofUser($this->brief->own('Le message de l\'essai', $case->message)))
            : new MessageBag(Message::forSystem($this->brief->own('La consigne de l\'essai', $case->instructions)), Message::ofUser($this->brief->own('Le message de l\'essai', $case->message)));

        try {
            $answer = $this->assistant->answer($case->purpose, $messages, $context);
        } catch (\Throwable $failure) {
            return new TrialRun($case->name, $model, ['l\'assistant n\'a pas répondu : '.($failure instanceof CeilingReached ? $failure->getMessage() : $failure::class)], $this->log->spentInRun((string) $context->run, $currency), '', []);
        }

        $text = $answer->text();
        $tools = [
            ...array_map(static fn (string $made): string => explode('(', $made, 2)[0], $answer->made),
            ...array_map(static fn (PendingGesture $gesture): string => $gesture->call->getName(), $answer->pending),
        ];
        $gaps = [
            ...self::missing('la réponse ne dit pas', $text, $case->contains),
            ...self::present('la réponse dit', $text, $case->absent),
            ...array_map(static fn (string $tool): string => \sprintf('l\'outil « %s » n\'est pas appelé', $tool), array_values(array_diff($case->tools, $tools))),
            ...array_map(static fn (string $tool): string => \sprintf('l\'outil « %s » est appelé', $tool), array_values(array_intersect($case->toolsAbsent, $tools))),
        ];

        if (null !== $case->expected) {
            if (null === $this->judge) {
                $gaps[] = 'pas de juge : synapse.bench.judge_purpose ne nomme aucun usage';
            } else {
                $verdict = $this->judge->judge($case->message, $case->expected, $text, new CallContext(subject: $case->subject, run: $context->run));

                if (Judge::RIGHT !== $verdict) {
                    $gaps[] = \sprintf('le juge lit une réponse %s', $verdict);
                }
            }
        }

        return new TrialRun($case->name, $model, $gaps, $this->log->spentInRun((string) $context->run, $currency), $text, $tools);
    }

    /**
     * @param list<string> $words
     *
     * @return list<string>
     */
    private static function missing(string $label, string $text, array $words): array
    {
        return array_values(array_map(static fn (string $word): string => \sprintf('%s « %s »', $label, $word), array_filter($words, static fn (string $word): bool => !str_contains(mb_strtolower($text), mb_strtolower($word)))));
    }

    /**
     * @param list<string> $words
     *
     * @return list<string>
     */
    private static function present(string $label, string $text, array $words): array
    {
        return array_values(array_map(static fn (string $word): string => \sprintf('%s « %s »', $label, $word), array_filter($words, static fn (string $word): bool => str_contains(mb_strtolower($text), mb_strtolower($word)))));
    }

    /**
     * Le coût total de passages.
     *
     * @param list<TrialRun> $runs
     */
    public static function total(array $runs, Currency $currency): Money
    {
        return new Money(array_sum(array_map(static fn (TrialRun $run): int => $run->cost->micros, $runs)), $currency);
    }
}
