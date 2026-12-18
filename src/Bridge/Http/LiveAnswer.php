<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Http;

use ArnaudMoncondhuy\Synapse\Agent\Answer;
use ArnaudMoncondhuy\Synapse\Agent\PendingGesture;
use ArnaudMoncondhuy\Synapse\Agent\Step;
use ArnaudMoncondhuy\Synapse\Agent\Text;
use ArnaudMoncondhuy\Synapse\CeilingReached;
use ArnaudMoncondhuy\Synapse\NoSettings;
use ArnaudMoncondhuy\Synapse\UncleanableImage;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Une réponse donnée en direct au navigateur, en événements envoyés par le serveur.
 *
 * Quatre événements, chacun avec ses données en JSON : `step` (`label`, `tool`) pendant que
 * l'assistant travaille, `text` (`text`) pour chaque morceau de la réponse, `done` à la fin
 * (`ending`, `text`, `pending` : les gestes qui attendent l'accord, avec leur `id` et leur
 * `description`, `made` : le nombre d'appels d'outils faits, plus ce que l'application ajoute), et `error` (`message`, une phrase à montrer
 * telle quelle) quand la réponse n'a pas pu se faire.
 *
 * Une personne qui ferme la page n'arrête pas la réponse : elle va jusqu'au bout et se garde, pour
 * être lue au retour. Pendant un long silence du modèle, un commentaire `: ping` part toutes les
 * dix secondes, si le client HTTP de la plateforme bat ({@see PulsingHttpClient}) : la connexion
 * reste ouverte.
 */
final class LiveAnswer
{
    public const string NOT_READY = 'L\'assistant n\'est pas encore réglé. La personne qui s\'en occupe doit d\'abord enregistrer ses réglages.';

    public const string SPENT = 'L\'assistant a dépensé ce qui lui est permis pour le moment. Réessayez plus tard.';

    public const string UNREADABLE_IMAGE = 'Cette image ne peut pas être envoyée : son format n\'est pas reconnu. Essayez avec une photo en JPEG ou en PNG.';

    public const string FAILED = 'L\'assistant n\'a pas pu répondre. Réessayez dans un instant.';

    /**
     * @param \Generator<int, object, mixed, Answer>        $live les événements que la personne ne lit pas sont passés
     * @param (\Closure(Answer): array<string, mixed>)|null $done ce que l'application ajoute à l'événement de fin
     */
    public static function of(\Generator $live, ?\Closure $done = null, LoggerInterface $logger = new NullLogger(), ?Pulse $pulse = null): StreamedResponse
    {
        return new StreamedResponse(static function () use ($live, $done, $logger, $pulse): void {
            ignore_user_abort(true);
            $pulse?->watch(static function (): void {
                self::write(": ping\n\n");
            });

            try {
                foreach ($live as $event) {
                    match (true) {
                        $event instanceof Step => self::send('step', ['label' => $event->label, 'tool' => $event->tool]),
                        $event instanceof Text => self::send('text', ['text' => $event->text]),
                        default => null,
                    };
                }

                $answer = $live->getReturn();
                self::send('done', [
                    'ending' => $answer->ending->value,
                    'text' => $answer->text(),
                    'pending' => array_map(static fn (PendingGesture $gesture): array => ['id' => $gesture->id(), 'description' => $gesture->description], $answer->pending),
                    'made' => \count($answer->made),
                ] + (null === $done ? [] : $done($answer)));
            } catch (\Throwable $failure) {
                if (!$failure instanceof CeilingReached && !$failure instanceof NoSettings && !$failure instanceof UncleanableImage) {
                    $logger->error('Une réponse en direct a échoué.', ['exception' => $failure::class, 'code' => $failure->getCode()]);
                }

                self::send('error', ['message' => self::sentence($failure)]);
            } finally {
                $pulse?->forget();
            }
        }, 200, [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    public static function sentence(\Throwable $failure): string
    {
        return match (true) {
            $failure instanceof NoSettings => self::NOT_READY,
            $failure instanceof CeilingReached => self::SPENT,
            $failure instanceof UncleanableImage => self::UNREADABLE_IMAGE,
            default => self::FAILED,
        };
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function send(string $event, array $data): void
    {
        self::write('event: '.$event."\n".'data: '.json_encode($data, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_INVALID_UTF8_SUBSTITUTE)."\n\n");
    }

    private static function write(string $text): void
    {
        echo $text;

        if (ob_get_level() > 0) {
            ob_flush();
        }

        flush();
    }
}
