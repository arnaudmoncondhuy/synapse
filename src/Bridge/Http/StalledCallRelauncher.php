<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Http;

use Psr\Log\LoggerInterface;
use Symfony\Component\HttpClient\AsyncDecoratorTrait;
use Symfony\Component\HttpClient\Response\AsyncContext;
use Symfony\Component\HttpClient\Response\AsyncResponse;
use Symfony\Contracts\HttpClient\ChunkInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Relance un appel au modèle qui reste muet, avant qu'il ait rien rendu.
 *
 * **Un fournisseur qui ne répond qu'une fois sa réponse prête** envoie l'en-tête et le texte
 * ensemble, au bout de quelques secondes d'ordinaire. Mais un appel reste parfois une à deux
 * minutes sans rien rendre, quand le même, renvoyé, répond en quelques secondes. Au-delà de
 * {@see self::PATIENCE} secondes de silence, l'appel est donc abandonné et renvoyé, au plus
 * {@see self::RELAUNCHES} fois, et chaque relance se dit au journal.
 *
 * **Rien n'est relancé qui ait commencé d'arriver.** L'en-tête est retenu jusqu'au premier
 * morceau de texte : tant que rien n'est passé, renvoyer l'appel ne montre rien deux fois.
 *
 * **Le dernier essai garde toute la patience**, {@see self::LAST_PATIENCE} secondes : une
 * recherche sur le web se fait chez le fournisseur à l'intérieur d'un seul appel, et peut rester
 * longtemps silencieuse avant d'aboutir.
 */
final class StalledCallRelauncher implements HttpClientInterface
{
    use AsyncDecoratorTrait;

    /** Un modèle qui réfléchit ou tient une forme imposée peut rester trente secondes muet : relancer plus tôt paierait deux fois la même réponse. */
    public const int PATIENCE = 45;

    public const int RELAUNCHES = 2;

    public const int LAST_PATIENCE = 240;

    public function __construct(
        HttpClientInterface $client,
        private readonly LoggerInterface $logger,
        private readonly int $patience = self::PATIENCE,
        private readonly int $lastPatience = self::LAST_PATIENCE,
    ) {
        $this->client = $client;
    }

    /**
     * @param array<string, mixed> $options
     */
    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        // Le silence se relève à ce rythme : c'est à chaque relevé qu'on décide de relancer,
        // d'attendre encore ou d'abandonner.
        $options['timeout'] = $this->patience;

        $relaunched = 0;
        $quietSince = microtime(true);
        $held = null;
        $passed = false;

        return new AsyncResponse($this->client, $method, $url, $options, function (ChunkInterface $chunk, AsyncContext $context) use ($method, $url, $options, &$relaunched, &$quietSince, &$held, &$passed): \Generator {
            if ($context->getInfo('canceled')) {
                yield $chunk;

                return;
            }

            if ($chunk->isTimeout()) {
                $quiet = microtime(true) - $quietSince;

                if (!$passed && $relaunched < self::RELAUNCHES && $quiet >= $this->patience) {
                    ++$relaunched;
                    $held = null;
                    $quietSince = microtime(true);

                    $this->logger->warning(\sprintf('Le modèle n\'a rien rendu en %d s : l\'appel est relancé (relance %d sur %d).', (int) $quiet, $relaunched, self::RELAUNCHES), [
                        'secondes' => (int) $quiet,
                        'relance' => $relaunched,
                    ]);

                    $context->getResponse()->cancel();
                    $context->replaceRequest($method, $url, $options);

                    return;
                }

                // Le dernier essai attend jusqu'au bout, puis laisse remonter le silence comme une
                // panne, ainsi qu'il l'aurait fait sans relance.
                if ($quiet >= $this->lastPatience) {
                    yield $chunk;
                }

                return;
            }

            $quietSince = microtime(true);

            // Une panne de transport remonte telle quelle : ce n'est pas un silence, et le client
            // qui est dessous sait déjà quand la redemander.
            if (null !== $chunk->getError() || null !== $chunk->getInformationalStatus()) {
                yield $chunk;

                return;
            }

            if ($chunk->isFirst() && !$passed) {
                $held = $chunk;

                return;
            }

            if (null !== $held) {
                $passed = true;
                yield $held;
                $held = null;
            }

            yield $chunk;
        });
    }
}
