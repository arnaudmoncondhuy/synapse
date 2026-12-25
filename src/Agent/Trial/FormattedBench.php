<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Agent\Trial;

use ArnaudMoncondhuy\Synapse\Brief;
use ArnaudMoncondhuy\Synapse\CallContext;
use ArnaudMoncondhuy\Synapse\CallLog;
use ArnaudMoncondhuy\Synapse\CeilingReached;
use ArnaudMoncondhuy\Synapse\Currency;
use ArnaudMoncondhuy\Synapse\Gateway\Gateway;
use ArnaudMoncondhuy\Synapse\SettingsStore;
use ArnaudMoncondhuy\Synapse\TrialCall;
use Psr\Clock\ClockInterface;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Result\MultiPartResult;
use Symfony\AI\Platform\Result\ObjectResult;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Uid\Uuid;

/**
 * Le banc des appels à format fixe : chaque cas joué en répétition, par l'appel de l'application
 * ou par l'appel écrit dans le cas, puis jugé champ par champ, sans IA. Chaque passage s'écrit au
 * journal des appels, avec son coût.
 */
final readonly class FormattedBench
{
    /** @var array<string, TrialCall> */
    private array $calls;

    /**
     * @param iterable<TrialCall> $calls les appels de l'application
     */
    public function __construct(
        private Gateway $gateway,
        private CallLog $log,
        private SettingsStore $settings,
        iterable $calls = [],
        private ClockInterface $clock = new NativeClock(),
        private Brief $brief = new Brief(),
    ) {
        $named = [];

        foreach ($calls as $call) {
            $named[$call->name()] = $call;
        }

        $this->calls = $named;
    }

    /**
     * @return list<string> les noms des appels de l'application
     */
    public function calls(): array
    {
        return array_keys($this->calls);
    }

    /**
     * @param list<FormattedCase> $cases
     * @param list<?string>       $models les modèles des réglages à comparer ; nul pour celui de l'usage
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

    private function once(FormattedCase $case, ?string $model): TrialRun
    {
        $currency = $this->settings->current()?->settings()->exchange->reference ?? Currency::Usd;
        $context = new CallContext(run: Uuid::v7()->toRfc4122(), model: $model, rehearsal: true);
        $spent = fn () => $this->log->spentInRun((string) $context->run, $currency);

        try {
            $fields = $this->fieldsOf($case, $context);
        } catch (\Throwable $failure) {
            return new TrialRun($case->name, $model, ['l\'appel n\'a pas abouti : '.($failure instanceof CeilingReached || $failure instanceof \UnexpectedValueException ? $failure->getMessage() : $failure::class)], $spent(), '', []);
        }

        if (null === $fields) {
            return new TrialRun($case->name, $model, ['l\'appel n\'a rien rendu'], $spent(), '', []);
        }

        $now = $this->clock->now();
        $gaps = array_merge(...array_map(static fn (FieldExpectation $field): array => $field->gaps($fields, $now), $case->fields));

        return new TrialRun($case->name, $model, $gaps, $spent(), (string) json_encode($fields, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES), []);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fieldsOf(FormattedCase $case, CallContext $context): ?array
    {
        if (null !== $case->call) {
            $call = $this->calls[$case->call] ?? throw new \UnexpectedValueException(\sprintf('aucun appel de l\'application ne s\'appelle « %s »', $case->call));

            return $call->call($case->input, $context);
        }

        \assert(null !== $case->purpose && null !== $case->format);
        $messages = '' === trim($case->instructions)
            ? new MessageBag(Message::ofUser($this->brief->own('Le message de l\'essai', $case->message)))
            : new MessageBag(Message::forSystem($this->brief->own('La consigne de l\'essai', $case->instructions)), Message::ofUser($this->brief->own('Le message de l\'essai', $case->message)));

        return self::objectOf($this->gateway->ask($case->purpose, $messages, [
            'response_format' => ['type' => 'json_schema', 'json_schema' => ['name' => 'trial', 'schema' => $case->format, 'strict' => true]],
        ], $context));
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function objectOf(ResultInterface $result): ?array
    {
        $texts = [];

        foreach ($result instanceof MultiPartResult ? $result->getContent() : [$result] as $part) {
            if ($part instanceof ObjectResult && \is_array($part->getContent())) {
                return $part->getContent();
            }

            if ($part instanceof TextResult) {
                $texts[] = $part->getContent();
            }
        }

        $decoded = json_decode(trim((string) preg_replace('/^```[a-z]*\n?|```$/m', '', trim(implode('', $texts)))), true);

        return \is_array($decoded) ? $decoded : null;
    }
}
