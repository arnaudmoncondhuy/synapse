<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Memory;

use ArnaudMoncondhuy\Synapse\CallContext;
use ArnaudMoncondhuy\Synapse\EmbeddingResult;
use ArnaudMoncondhuy\Synapse\EmbeddingTask;
use ArnaudMoncondhuy\Synapse\Gateway\Ceilings;
use ArnaudMoncondhuy\Synapse\Gateway\Gateway;
use ArnaudMoncondhuy\Synapse\MemoryEmbeddings;
use ArnaudMoncondhuy\Synapse\Origins;
use ArnaudMoncondhuy\Synapse\Purpose;

/**
 * Les empreintes de la mémoire par la porte, sous l'usage des empreintes : comptées, plafonnées et
 * écrites au journal comme tout appel, de la longueur que la mémoire range, pour le compte dont
 * c'est la mémoire.
 *
 * **Le rangement laisse aux recherches du jour une part des plafonds de cet usage** (celui de
 * l'usage, et celui de la personne pour cet usage) : un jour de rattrapage, il s'arrête avant de
 * les user, et reprend le lendemain ; les recherches, elles, gardent le sens au lieu de retomber sur
 * les mots seuls. La recherche n'est pas freinée par cette part : seuls les plafonds eux-mêmes
 * l'arrêtent.
 */
final readonly class GatewayMemoryEmbeddings implements MemoryEmbeddings
{
    /**
     * La part de départ : une empreinte de recherche coûte un millionième de dollar, un dixième du
     * plafond suffit large aux recherches d'une journée (règle venue de Jarvis, le 22/12/2026).
     */
    public const float SEARCH_SHARE = 0.1;

    /**
     * Le nom que porte au journal l'empreinte d'une recherche, sous ce qui l'a demandée : une
     * application le déclare comme événement de sa tâche des empreintes.
     */
    public const string SEARCH_ORIGIN = 'synapse:memory-search';

    /**
     * @param int       $dimensions  la longueur d'empreinte que la mémoire range
     * @param ?Ceilings $ceilings    les plafonds qui gardent la part des recherches ; nuls, rien n'est gardé
     * @param float     $searchShare la part des plafonds du jour que le rangement laisse aux recherches, entre 0 et 1
     * @param ?Origins  $origins     ce qui a lancé le travail en cours, pour nommer la recherche au journal
     */
    public function __construct(
        private Gateway $gateway,
        private Purpose $purpose,
        private int $dimensions = 3072,
        private ?Ceilings $ceilings = null,
        private float $searchShare = self::SEARCH_SHARE,
        private ?Origins $origins = null,
    ) {
        if ($searchShare < 0.0 || $searchShare > 1.0) {
            throw new \InvalidArgumentException(\sprintf('La part du plafond gardée aux recherches est entre 0 et 1 : %s n\'en est pas une.', $searchShare));
        }
    }

    public function documents(string $account, array $texts): EmbeddingResult
    {
        $refusal = $this->ceilings?->shareRefusal($this->purpose, $this->searchShare, $account);

        if (null !== $refusal) {
            throw $refusal;
        }

        return $this->gateway->embed($this->purpose, $texts, EmbeddingTask::Document, $this->dimensions, new CallContext($account));
    }

    public function query(string $account, string $text): EmbeddingResult
    {
        $embed = fn (): EmbeddingResult => $this->gateway->embed($this->purpose, [$text], EmbeddingTask::Query, $this->dimensions, new CallContext($account));

        return null === $this->origins ? $embed() : $this->origins->during(self::SEARCH_ORIGIN, $embed);
    }
}
