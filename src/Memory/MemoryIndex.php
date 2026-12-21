<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Memory;

use ArnaudMoncondhuy\Synapse\CallContext;
use ArnaudMoncondhuy\Synapse\CeilingReached;
use ArnaudMoncondhuy\Synapse\EmbeddingTask;
use ArnaudMoncondhuy\Synapse\EmbeddingText;
use ArnaudMoncondhuy\Synapse\Gateway\Gateway;
use ArnaudMoncondhuy\Synapse\MemoryChunk;
use ArnaudMoncondhuy\Synapse\MemoryChunks;
use ArnaudMoncondhuy\Synapse\Purpose;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Tient à jour la mémoire d'un compte à partir des morceaux que l'application en fait : seul ce qui
 * a changé se refait (et son empreinte se recalcule), ce qui n'existe plus s'oublie, puis les
 * empreintes qui manquent se calculent par la porte, comptées et plafonnées. Un morceau vide ne se
 * range jamais.
 *
 * Ce qui fait un morceau, et ce qui n'y entre pas (une note secrète), est l'affaire de
 * l'application ; les faits du paquet se découpent par {@see FactChunks}.
 */
final readonly class MemoryIndex
{
    /** Combien d'empreintes se calculent au plus par passage : l'existant se rattrape en quelques passages. */
    public const int SENSE_PER_PASS = 500;

    /** Combien de morceaux se demandent à la porte d'un coup ; elle redécoupe selon le fournisseur. */
    private const int BATCH = 200;

    /**
     * @param ?Purpose $purpose    l'usage sous lequel se calculent les empreintes ; nul : par les mots seuls
     * @param int      $dimensions la longueur d'empreinte que l'application range
     */
    public function __construct(
        private MemoryChunks $chunks,
        private ?Gateway $gateway = null,
        private ?Purpose $purpose = null,
        private int $dimensions = 3072,
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * Range ce qui a changé, oublie ce qui n'existe plus, puis calcule les empreintes qui manquent.
     *
     * @param iterable<MemoryChunk> $chunks tous les morceaux du compte, tels qu'ils sont aujourd'hui
     */
    public function refresh(string $account, iterable $chunks, int $sensePerPass = self::SENSE_PER_PASS): IndexPass
    {
        $before = $this->chunks->digests($account);
        $kept = 0;
        $seen = [];

        foreach ($chunks as $chunk) {
            // La porte refuse un texte vide : un seul suffirait à faire échouer tout un paquet.
            if ('' === trim($chunk->text)) {
                continue;
            }

            $key = $chunk->key();
            $seen[$key] = true;

            if (($before[$key] ?? null) !== $chunk->digest()) {
                $this->chunks->keep($account, $chunk);
                ++$kept;
            }
        }

        $forgotten = $this->chunks->forget($account, array_values(array_diff(array_map('strval', array_keys($before)), array_map('strval', array_keys($seen)))));

        return new IndexPass($kept, $forgotten, $this->sense($account, $sensePerPass));
    }

    /**
     * Calcule les empreintes qui manquent, les plus récentes d'abord, par paquets ; passé un
     * plafond, ou le fournisseur en panne, le reste attend le passage suivant.
     */
    public function sense(string $account, int $limit = self::SENSE_PER_PASS): int
    {
        if (null === $this->gateway || null === $this->purpose) {
            return 0;
        }

        $done = 0;

        while ($done < $limit) {
            $waiting = $this->chunks->awaitingSense($account, min(self::BATCH, $limit - $done));

            if ([] === $waiting) {
                break;
            }

            try {
                $answer = $this->gateway->embed(
                    $this->purpose,
                    array_map(static fn (array $row): EmbeddingText => new EmbeddingText($row['text'], '' === trim($row['title']) ? null : $row['title']), $waiting),
                    EmbeddingTask::Document,
                    $this->dimensions,
                    new CallContext($account),
                );
            } catch (CeilingReached) {
                $this->logger->info('Les empreintes de la mémoire attendent : un plafond est atteint.');
                break;
            } catch (\Throwable $failure) {
                $this->logger->warning('Les empreintes de la mémoire n\'ont pas pu se calculer : {error}.', ['error' => $failure::class]);
                break;
            }

            foreach ($waiting as $index => $row) {
                $this->chunks->sense($row['id'], $answer->vectors[$index], $answer->model);
            }

            $done += \count($waiting);
        }

        return $done;
    }
}
