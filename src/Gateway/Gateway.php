<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Gateway;

use ArnaudMoncondhuy\Synapse\CallContext;
use ArnaudMoncondhuy\Synapse\CallLog;
use ArnaudMoncondhuy\Synapse\CallRecord;
use ArnaudMoncondhuy\Synapse\Capability;
use ArnaudMoncondhuy\Synapse\CeilingReached;
use ArnaudMoncondhuy\Synapse\Family;
use ArnaudMoncondhuy\Synapse\ImageMetadata;
use ArnaudMoncondhuy\Synapse\Money;
use ArnaudMoncondhuy\Synapse\NoSettings;
use ArnaudMoncondhuy\Synapse\Outcome;
use ArnaudMoncondhuy\Synapse\Purpose;
use ArnaudMoncondhuy\Synapse\Safeguards;
use ArnaudMoncondhuy\Synapse\SettingsStore;
use ArnaudMoncondhuy\Synapse\UncleanableImage;
use ArnaudMoncondhuy\Synapse\UnsupportedCapability;
use ArnaudMoncondhuy\Synapse\Usage;
use Psr\Clock\ClockInterface;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\AI\Platform\Message\Content\ContentInterface;
use Symfony\AI\Platform\Message\Content\File;
use Symfony\AI\Platform\Message\Content\Image;
use Symfony\AI\Platform\Message\Content\Text;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\MessageInterface;
use Symfony\AI\Platform\Message\SystemMessage;
use Symfony\AI\Platform\Message\ToolCallMessage;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Result\DeferredResult;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\StreamResult;
use Symfony\AI\Platform\TokenUsage\TokenUsageInterface;
use Symfony\Component\Uid\Uuid;

/**
 * La seule porte vers les modèles.
 *
 * Chaque appel dit à quoi il sert. La porte choisit le modèle qui tient le rôle de cet usage,
 * lui dit combien réfléchir, vérifie les plafonds, envoie, et écrit l'appel au journal avec ce
 * qu'il a coûté : qu'il ait répondu, échoué ou été refusé.
 *
 * Un appel se compte dès que la réponse est arrivée, même si elle ne se lit pas ensuite ; un
 * appel que le fournisseur rejette par une erreur ne se paie pas.
 */
final readonly class Gateway
{
    public function __construct(
        private SettingsStore $settings,
        private ContainerInterface $platforms,
        private Ceilings $ceilings,
        private CallLog $log,
        private ClockInterface $clock,
        private LoggerInterface $logger = new NullLogger(),
        private string $safeguards = Safeguards::BLOCK,
    ) {
    }

    /**
     * Si une réponse en flux de cet usage se compte entière. Les recherches sur internet de Gemini
     * ne se comptent que dans une réponse entière : un appel qui peut en faire se demande donc
     * entier.
     *
     * @param list<Capability> $capabilities
     */
    public function countsWhenStreamed(Purpose $purpose, array $capabilities): bool
    {
        if (!\in_array(Capability::WebSearch, $capabilities, true)) {
            return true;
        }

        return Family::Gemini !== $this->settings->current()?->settings()->route($purpose->role())?->family;
    }

    /**
     * Envoie et attend la réponse entière.
     *
     * @param array<mixed>|string|object $input        ce qu'attend la plateforme : un sac de messages, le plus souvent
     * @param array<string, mixed>       $options      les réglages propres à cet appel, qui l'emportent sur ceux du rôle
     * @param list<Capability>           $capabilities ce que le fournisseur doit pouvoir faire lui-même
     *
     * @throws CeilingReached        quand un plafond est atteint ; l'appel n'est pas parti
     * @throws NoSettings            quand aucun réglage ne dit quel modèle tient le rôle ; l'appel n'est pas parti
     * @throws UnsupportedCapability quand le modèle du rôle ne sait pas faire ce qui est demandé ; l'appel n'est pas parti
     */
    public function ask(Purpose $purpose, array|string|object $input, array $options = [], CallContext $context = new CallContext(), array $capabilities = []): ResultInterface
    {
        $call = $this->open($purpose, $context);
        $deferred = $this->send($call, $input, ['stream' => false] + $options, $capabilities);

        try {
            $result = $deferred->getResult();
        } catch (\Throwable $failure) {
            $usage = $this->usageOfUnreadable($deferred, ['stream' => false] + $options);
            $this->close($call, null === $usage ? Outcome::Failed : Outcome::Unreadable, $usage, $failure);

            throw $failure;
        }

        $usage = $result->getMetadata()->get('token_usage');
        $this->close($call, Outcome::Answered, $usage instanceof TokenUsageInterface ? $usage : null, null, self::rawData($deferred));

        return $result;
    }

    /**
     * Envoie et rend la réponse en flux. L'appel s'écrit au journal quand le flux se termine,
     * casse, ou cesse d'être lu.
     *
     * @param array<mixed>|string|object $input
     * @param array<string, mixed>       $options
     * @param list<Capability>           $capabilities
     *
     * @throws CeilingReached        quand un plafond est atteint ; l'appel n'est pas parti
     * @throws NoSettings            quand aucun réglage ne dit quel modèle tient le rôle ; l'appel n'est pas parti
     * @throws UnsupportedCapability quand le modèle du rôle ne sait pas faire ce qui est demandé ; l'appel n'est pas parti
     */
    public function stream(Purpose $purpose, array|string|object $input, array $options = [], CallContext $context = new CallContext(), array $capabilities = []): StreamResult
    {
        $call = $this->open($purpose, $context);
        $deferred = $this->send($call, $input, ['stream' => true] + $options, $capabilities);

        try {
            $result = $deferred->getResult();
        } catch (\Throwable $failure) {
            $this->close($call, Outcome::Failed, null, $failure);

            throw $failure;
        }

        if (!$result instanceof StreamResult) {
            $this->close($call, Outcome::Unreadable, null, null);

            throw new \LogicException(\sprintf('Le modèle « %s » n\'a pas répondu en flux.', $call->route->model));
        }

        $result->addListener(new StreamRecorder(
            fn (Outcome $outcome, ?TokenUsageInterface $usage, ?\Throwable $error) => $this->close($call, $outcome, $usage, $error),
        ));

        return $result;
    }

    /**
     * @throws NoSettings
     * @throws CeilingReached
     */
    private function open(Purpose $purpose, CallContext $context): OpenCall
    {
        $settings = $this->settings->current()?->settings() ?? throw NoSettings::yet();
        $route = $settings->route($purpose->role()) ?? throw NoSettings::forRole($purpose->role(), $purpose);
        $call = new OpenCall($purpose, $route, $settings->exchange, $context, $this->clock->now(), hrtime(true));

        try {
            $this->ceilings->check($settings, $purpose);
        } catch (CeilingReached $refusal) {
            $this->close($call, Outcome::Refused, null, $refusal);

            throw $refusal;
        }

        return $call;
    }

    /**
     * @param array<mixed>|string|object $input
     * @param array<string, mixed>       $options
     * @param list<Capability>           $capabilities
     */
    private function send(OpenCall $call, array|string|object $input, array $options, array $capabilities): DeferredResult
    {
        $route = $call->route;

        try {
            $settings = array_replace_recursive(
                null === $route->thinking ? [] : FamilyDialect::thinkingOptions($route->family, $route->thinking),
                FamilyDialect::capabilityOptions($route->family, $route->model, $capabilities),
            );

            $platform = $this->platforms->get($route->platform);
            \assert($platform instanceof PlatformInterface);

            return $platform->invoke($route->model, $this->prepared($input, $route->family), array_replace_recursive($settings, $options));
        } catch (\Throwable $failure) {
            $this->close($call, Outcome::Failed, null, $failure);

            throw $failure;
        }
    }

    /**
     * Une conversation part avec sa consigne suivie des protections : une consigne réécrite sans
     * elles, ou une conversation sans consigne, les reçoit quand même. Chaque image y part sans ses
     * informations cachées. Un fichier que la famille ne prend pas dans la réponse d'un outil y est
     * remplacé par une phrase qui le dit. Une autre entrée (un texte à lire à voix haute, à transformer en
     * empreinte) n'a pas de consigne, et part telle quelle.
     *
     * @param array<mixed>|string|object $input
     *
     * @return array<mixed>|string|object
     *
     * @throws UncleanableImage
     */
    private function prepared(array|string|object $input, Family $family): array|string|object
    {
        if (!$input instanceof MessageBag) {
            return $input;
        }

        $content = $input->getSystemMessage()?->getContent();

        if (null !== $content && !\is_string($content)) {
            throw new \LogicException('Une consigne de l\'IA s\'écrit en texte, pour que ses protections s\'y ajoutent.');
        }

        $messages = array_map(static fn (MessageInterface $message): MessageInterface => self::withCarriedFiles(self::withCleanImages($message), $family), $input->getMessages());

        return new MessageBag(...$messages)
            ->withId($input->getId())
            ->withSystemMessage(new SystemMessage(Safeguards::onto($content ?? '', $this->safeguards)));
    }

    private static function withCarriedFiles(MessageInterface $message, Family $family): MessageInterface
    {
        if (!$message instanceof ToolCallMessage) {
            return $message;
        }

        $parts = array_map(static fn (ContentInterface $part): ContentInterface => $part instanceof Text || !$part instanceof File || FamilyDialect::carriesInToolResult($family, $part)
            ? $part
            : new Text(\sprintf(FamilyDialect::UNREADABLE_FILE, $part->getFilename() ?? '')), $message->getContent());

        return $parts === $message->getContent() ? $message : Message::ofToolCall($message->getToolCall(), ...$parts);
    }

    /**
     * @throws UncleanableImage
     */
    private static function withCleanImages(MessageInterface $message): MessageInterface
    {
        if (!$message instanceof UserMessage || !$message->hasImageContent()) {
            return $message;
        }

        return new UserMessage(...array_map(static function (ContentInterface $part): ContentInterface {
            if (!$part instanceof Image) {
                return $part;
            }

            $clean = ImageMetadata::strip($part->asBinary(), $part->getFormat()) ?? throw UncleanableImage::of($part->getFormat());

            return new Image($clean, $part->getFormat(), $part->asPath());
        }, $message->getContent()));
    }

    /**
     * Le relevé d'une réponse arrivée mais illisible, s'il se trouve dans la réponse brute.
     *
     * @param array<string, mixed> $options
     */
    private function usageOfUnreadable(DeferredResult $deferred, array $options): ?TokenUsageInterface
    {
        try {
            return $deferred->getResultConverter()->getTokenUsageExtractor()?->extract($deferred->getRawResult(), $options);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @return array<mixed>|null
     */
    private static function rawData(DeferredResult $deferred): ?array
    {
        try {
            return $deferred->getRawResult()->getData();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param array<mixed>|null $raw la réponse brute, quand elle est entière
     */
    private function close(OpenCall $call, Outcome $outcome, ?TokenUsageInterface $reported, ?\Throwable $error, ?array $raw = null): void
    {
        $route = $call->route;
        $usage = null === $reported || !$outcome->isBilled()
            ? new Usage()
            : FamilyDialect::usage($route->family, $reported, FamilyDialect::searches($route->family, $reported, $raw));
        $price = $route->tariff->at($call->startedAt);

        if (null === $price) {
            $this->logger->warning('Aucun prix connu pour le modèle {model} à la date de l\'appel : il est compté à zéro.', ['model' => $route->model]);
            $cost = Money::zero($call->exchange->reference);
        } else {
            $cost = $price->cost($usage);
        }

        $reference = $call->exchange->toReference($cost);

        try {
            $this->log->record($this->recordOf($call, $outcome, $usage, $cost, $reference, $error));
        } catch (\Throwable $failure) {
            $this->logger->critical('Un appel au modèle {model} n\'a pas pu s\'écrire au journal : sa dépense manquera aux plafonds.', [
                'model' => $route->model,
                'outcome' => $outcome->value,
                'cost_micros' => $cost->micros,
                'currency' => $cost->currency->value,
                'exception' => $failure,
            ]);
        }
    }

    private function recordOf(OpenCall $call, Outcome $outcome, Usage $usage, Money $cost, Money $reference, ?\Throwable $error): CallRecord
    {
        $route = $call->route;

        return new CallRecord(
            id: Uuid::v7()->toRfc4122(),
            purpose: (string) $call->purpose->value,
            role: $call->purpose->role(),
            model: $route->model,
            region: $route->region,
            startedAt: $call->startedAt,
            durationMs: intdiv(hrtime(true) - $call->startedNs, 1_000_000),
            outcome: $outcome,
            inputTokens: $usage->input,
            cacheReadTokens: $usage->cacheRead,
            cacheWriteTokens: $usage->cacheWrite,
            outputTokens: $usage->output,
            thinkingTokens: $usage->thinking,
            searches: $usage->searches,
            costMicros: $cost->micros,
            currency: $cost->currency,
            referenceCostMicros: $reference->micros,
            referenceCurrency: $reference->currency,
            error: null === $error ? null : new \ReflectionClass($error)->getShortName(),
            account: $call->context->account,
            subject: $call->context->subject,
            run: $call->context->run,
        );
    }
}
