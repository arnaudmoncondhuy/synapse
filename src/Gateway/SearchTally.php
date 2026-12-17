<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Gateway;

use Symfony\AI\Platform\Result\RawResultInterface;

/**
 * La réponse brute d'un appel en flux, relevée au passage : chaque recherche sur internet que
 * Gemini nomme dans un morceau du flux est retenue, pour que la réponse se donne en direct et que
 * ses recherches se comptent quand même.
 *
 * Une même requête nommée dans plusieurs morceaux ne se compte qu'une fois.
 */
final class SearchTally implements RawResultInterface
{
    /** @var array<string, true> */
    private array $queries = [];

    public function __construct(
        private readonly RawResultInterface $raw,
    ) {
    }

    public function getData(): array
    {
        $data = $this->raw->getData();
        $this->note($data);

        return $data;
    }

    public function getDataStream(): iterable
    {
        foreach ($this->raw->getDataStream() as $key => $chunk) {
            $this->note($chunk);

            yield $key => $chunk;
        }
    }

    public function getObject(): object
    {
        return $this->raw->getObject();
    }

    /**
     * Les recherches relevées jusqu'ici, dans la forme d'une réponse entière de Gemini.
     *
     * @return array{candidates: list<array{groundingMetadata: array{webSearchQueries: list<string>}}>}
     */
    public function searched(): array
    {
        return ['candidates' => [['groundingMetadata' => ['webSearchQueries' => array_map('strval', array_keys($this->queries))]]]];
    }

    /**
     * @param array<mixed> $chunk
     */
    private function note(array $chunk): void
    {
        $candidates = \is_array($chunk['candidates'] ?? null) ? $chunk['candidates'] : [];

        foreach ($candidates as $candidate) {
            $queries = \is_array($candidate) && \is_array($candidate['groundingMetadata'] ?? null) ? ($candidate['groundingMetadata']['webSearchQueries'] ?? []) : [];

            foreach (\is_array($queries) ? $queries : [] as $query) {
                if (\is_string($query)) {
                    $this->queries[$query] = true;
                }
            }
        }
    }
}
