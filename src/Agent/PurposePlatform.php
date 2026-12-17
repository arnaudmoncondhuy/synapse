<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Agent;

use ArnaudMoncondhuy\Synapse\CallContext;
use ArnaudMoncondhuy\Synapse\CallLog;
use ArnaudMoncondhuy\Synapse\Capability;
use ArnaudMoncondhuy\Synapse\Gateway\Gateway;
use ArnaudMoncondhuy\Synapse\Money;
use ArnaudMoncondhuy\Synapse\Purpose;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\ModelCatalog\FallbackModelCatalog;
use Symfony\AI\Platform\ModelCatalog\ModelCatalogInterface;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Result\DeferredResult;
use Symfony\AI\Platform\Result\InMemoryRawResult;
use Symfony\AI\Platform\Result\StreamResult;

/**
 * La porte unique, vue par la boucle d'agent comme une plateforme : chaque aller-retour de la
 * réponse passe par elle, avec l'usage et le contexte de la réponse, et se compte comme un appel.
 *
 * Le modèle nommé par la boucle est ignoré : c'est le rôle de l'usage qui le choisit. Chaque
 * aller-retour attend sa réponse entière, ou la reçoit en flux quand la réponse se donne en direct. Avant chaque aller-retour, la dépense déjà faite par la
 * réponse se compare à son plafond.
 *
 * @internal
 */
final readonly class PurposePlatform implements PlatformInterface
{
    /**
     * @param list<Capability> $capabilities
     */
    public function __construct(
        private Gateway $gateway,
        private CallLog $log,
        private Purpose $purpose,
        private CallContext $context,
        private array $capabilities,
        private ?Money $ceiling,
        private bool $live = false,
    ) {
    }

    public function invoke(string|Model $model, array|string|object $input, array $options = []): DeferredResult
    {
        $this->checkCeiling();

        unset($options['stream']);

        if ($this->live && $this->gateway->countsWhenStreamed($this->purpose, $this->capabilities)) {
            $stream = $this->gateway->stream($this->purpose, $input, $options, $this->context, $this->capabilities);

            // Un flux neuf, qui relit celui de la porte : la boucle y pose ses propres écouteurs, et
            // l'usage n'est relevé qu'une fois.
            $result = new StreamResult((static fn (): \Generator => yield from $stream->getContent())());
        } else {
            $result = $this->gateway->ask($this->purpose, $input, $options, $this->context, $this->capabilities);
        }

        return new DeferredResult(new ConvertedResult($result), new InMemoryRawResult());
    }

    public function getModelCatalog(): ModelCatalogInterface
    {
        return new FallbackModelCatalog();
    }

    /**
     * @throws AnswerCeilingReached
     */
    private function checkCeiling(): void
    {
        if (null === $this->ceiling || null === $this->context->run) {
            return;
        }

        $spent = $this->log->spentInRun($this->context->run, $this->ceiling->currency);

        if ($spent->isAtLeast($this->ceiling)) {
            throw AnswerCeilingReached::of($spent, $this->ceiling);
        }
    }
}
