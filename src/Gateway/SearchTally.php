<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Gateway;

use Symfony\AI\Platform\Result\RawResultInterface;

/**
 * La réponse brute d'un appel en flux, relevée au passage : chaque recherche sur internet que
 * Gemini nomme dans un morceau du flux est retenue, pour que la réponse se donne en direct et que
 * ses recherches se comptent quand même ; les pages trouvées, que Gemini et Claude nomment dans
 * le flux, aussi.
 *
 * Une même requête nommée dans plusieurs morceaux ne se compte qu'une fois.
 */
final class SearchTally implements RawResultInterface
{
    /** @var array<string, true> */
    private array $queries = [];

    /** @var list<array<mixed>> */
    private array $chunks = [];

    /** @var list<array<mixed>> */
    private array $results = [];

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
     * Les recherches et les pages relevées jusqu'ici, dans la forme d'une réponse entière : celle
     * de Gemini pour ses recherches, celle de Claude pour ses résultats.
     *
     * @return array{candidates: list<array{groundingMetadata: array{webSearchQueries: list<string>, groundingChunks: list<array<mixed>>}}>, content: list<array<mixed>>}
     */
    public function searched(): array
    {
        return [
            'candidates' => [['groundingMetadata' => ['webSearchQueries' => array_map('strval', array_keys($this->queries)), 'groundingChunks' => $this->chunks]]],
            'content' => $this->results,
        ];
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

            $grounding = \is_array($candidate) && \is_array($candidate['groundingMetadata'] ?? null) ? ($candidate['groundingMetadata']['groundingChunks'] ?? []) : [];

            foreach (\is_array($grounding) ? $grounding : [] as $piece) {
                if (\is_array($piece)) {
                    $this->chunks[] = $piece;
                }
            }
        }

        $block = $chunk['content_block'] ?? null;

        if (\is_array($block) && 'web_search_tool_result' === ($block['type'] ?? null)) {
            $this->results[] = $block;
        }
    }
}
