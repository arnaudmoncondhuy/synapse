<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Agent;

use ArnaudMoncondhuy\Synapse\CallContext;
use ArnaudMoncondhuy\Synapse\Capability;
use ArnaudMoncondhuy\Synapse\Purpose;
use ArnaudMoncondhuy\Synapse\WebSource;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Result\MultiPartResult;
use Symfony\AI\Platform\Result\ResultInterface;

/**
 * Ce qu'une réponse a donné : comment elle s'est terminée, son résultat, la conversation où elle
 * s'inscrit, et les appels d'outils qu'elle a faits.
 *
 * Une réponse qui attend l'accord de la personne garde de quoi reprendre : la conversation jusqu'au
 * geste, et les gestes en attente.
 */
final readonly class Answer
{
    /**
     * @param list<PendingGesture> $pending      les gestes qui attendent l'accord de la personne
     * @param list<string>         $made         les appels d'outils faits, dans l'ordre
     * @param list<Capability>     $capabilities
     * @param list<string>|null    $tools        les outils permis à la réponse ; nul, tous
     * @param MessageBag           $asked        la conversation telle qu'elle a été confiée, avant tout outil
     * @param string|null          $shown        le texte tel qu'il se montre, une fois passé le garde-fou de sortie
     * @param list<WebSource>      $sources      les pages que le fournisseur a trouvées en cherchant sur internet
     */
    public function __construct(
        public Ending $ending,
        public ?ResultInterface $result,
        public MessageBag $messages,
        public MessageBag $asked,
        public Purpose $purpose,
        public CallContext $context,
        public array $pending = [],
        public array $made = [],
        public ?string $endedBy = null,
        public array $capabilities = [],
        public ?array $tools = null,
        public ?string $shown = null,
        public array $sources = [],
    ) {
    }

    /**
     * Le texte de la réponse, ou celui que rend l'outil qui l'a close.
     */
    public function text(): string
    {
        return $this->shown ?? (null === $this->result ? '' : self::textOf($this->result));
    }

    /**
     * La même réponse finie : montrée avec ce texte, que la conversation garde aussi à sa place,
     * et avec les pages trouvées en cherchant.
     *
     * @param list<WebSource> $sources
     */
    public function finished(?string $text, MessageBag $messages, array $sources): self
    {
        return new self($this->ending, $this->result, $messages, $this->asked, $this->purpose, $this->context, $this->pending, $this->made, $this->endedBy, $this->capabilities, $this->tools, $text, $sources);
    }

    /**
     * Le texte d'un résultat, sans ce que le modèle a pensé avant de répondre.
     */
    public static function textOf(ResultInterface $result): string
    {
        if ($result instanceof MultiPartResult) {
            return $result->asText();
        }

        $content = $result->getContent();

        return \is_string($content) ? $content : '';
    }

    public function run(): string
    {
        return (string) $this->context->run;
    }
}
