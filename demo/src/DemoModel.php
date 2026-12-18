<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Demo;

use Symfony\AI\Platform\ModelCatalog\FallbackModelCatalog;
use Symfony\AI\Platform\ModelRouter\CatalogBasedModelRouter;
use Symfony\AI\Platform\Platform;
use Symfony\AI\Platform\Provider;
use Symfony\AI\Platform\Result\BinaryResult;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
use Symfony\AI\Platform\Result\Stream\Delta\ToolCallComplete;
use Symfony\AI\Platform\Result\StreamResult;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Test\MockModelClient;
use Symfony\AI\Platform\Test\MockResultConverter;
use Symfony\AI\Platform\TokenUsage\TokenUsage;

/**
 * Un faux modèle, qui répond mot à mot et sans rien coûter.
 *
 * Il suit un petit scénario : un message qui parle d'un dossier le fait lire la fiche, et un
 * message qui demande de le classer lui fait proposer le geste ; tout autre message reçoit une
 * réponse qui montre la mise en forme.
 */
final class DemoModel
{
    private const string SHOWCASE = <<<'MD'
        Voici ce que je peux mettre en forme :

        - une **liste** à puces, avec du *texte en italique* ;
        - du `code en ligne` et un [lien](https://symfony.com) ;
        - un tableau :

        | Dossier | État |
        | --- | --- |
        | D-2026-014 | Réparé |
        | D-2026-015 | En attente |

        ```php
        echo 'Bonjour';
        ```

        Demandez-moi par exemple « Où en est le dossier D-2026-014 ? », ou « Classe le dossier D-2026-014 ».
        MD;

    public static function create(): Platform
    {
        $client = new MockModelClient(static function ($model, $payload, array $options): ResultInterface {
            $usage = new TokenUsage(promptTokens: 1200, completionTokens: 180);

            if (['AUDIO'] === ($options['generationConfig']['responseModalities'] ?? null)) {
                $sound = new BinaryResult(self::tone(), 'audio/L16;rate=24000');
                $sound->getMetadata()->add('token_usage', new TokenUsage(promptTokens: 40, completionTokens: 300));

                return $sound;
            }

            $text = self::answer(\is_array($payload) ? $payload : []);

            if (\is_string($text) && str_contains((string) json_encode($payload, \JSON_UNESCAPED_UNICODE), 'LUE À VOIX HAUTE')) {
                $text = '<voix>Voici ma réponse, lue à voix haute par la fausse voix de la démonstration.</voix>'.$text;
            }

            if (true !== ($options['stream'] ?? false)) {
                $result = new TextResult(\is_string($text) ? $text : '');
                $result->getMetadata()->add('token_usage', $usage);

                return $result;
            }

            return new StreamResult((static function () use ($text, $usage): \Generator {
                usleep(700_000);

                if ($text instanceof ToolCall) {
                    yield new ToolCallComplete([$text]);
                } else {
                    foreach (preg_split('/(?<= )/', $text) ?: [] as $word) {
                        usleep(45_000);
                        yield new TextDelta($word);
                    }
                }

                yield $usage;
            })());
        });

        return new Platform(
            [new Provider('demo', [$client], [new MockResultConverter()], new FallbackModelCatalog())],
            new CatalogBasedModelRouter(),
        );
    }

    /**
     * Deux notes brèves, en son brut de 16 bits : de quoi entendre que la lecture marche, sans
     * fournisseur.
     */
    private static function tone(): string
    {
        $pcm = '';

        foreach ([523.25, 659.25] as $frequency) {
            for ($sample = 0; $sample < 7200; ++$sample) {
                $fade = min(1.0, $sample / 600, (7200 - $sample) / 600);
                $pcm .= pack('v', (int) (sin(2 * \M_PI * $frequency * $sample / 24000) * 9000 * $fade) & 0xFFFF);
            }
        }

        return $pcm;
    }

    /**
     * @param array<mixed> $payload
     */
    private static function answer(array $payload): string|ToolCall
    {
        $said = '';
        $since = [];

        foreach (\is_array($payload['messages'] ?? null) ? $payload['messages'] : [] as $message) {
            if (!\is_array($message)) {
                continue;
            }

            if ('user' === ($message['role'] ?? null)) {
                $said = mb_strtolower((string) json_encode($message['content'] ?? '', \JSON_UNESCAPED_UNICODE));
                $since = [];
            } else {
                $since[] = (string) json_encode($message, \JSON_UNESCAPED_UNICODE);
            }
        }

        $after = implode("\n", $since);
        preg_match('/d-\d{4}-\d{3}/', $said, $found);
        $reference = strtoupper($found[0] ?? 'D-2026-014');

        return match (true) {
            str_contains($after, 'classé') => \sprintf('C\'est fait : le dossier **%s** est classé. Il n\'apparaîtra plus dans les dossiers ouverts.', $reference),
            str_contains($after, 'close_record') => \sprintf('Entendu, je laisse le dossier **%s** ouvert.', $reference),
            str_contains($said, 'class') || str_contains($said, 'ferme') => new ToolCall('call-'.bin2hex(random_bytes(4)), 'close_record', ['reference' => $reference]),
            str_contains($after, 'panne') => \sprintf("Le dossier **%s** concerne une panne d'imprimante chez Mme Martin.\n\n- ouvert le 2 décembre ;\n- réparé le 9 décembre.\n\nIl peut être classé : dites-le-moi si vous le voulez.", $reference),
            str_contains($said, 'dossier') => new ToolCall('call-'.bin2hex(random_bytes(4)), 'look_up_record', ['reference' => $reference]),
            default => self::SHOWCASE,
        };
    }
}
