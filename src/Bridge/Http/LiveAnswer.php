<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Http;

use ArnaudMoncondhuy\Synapse\Agent\Answer;
use ArnaudMoncondhuy\Synapse\Agent\PendingGesture;
use ArnaudMoncondhuy\Synapse\Agent\Step;
use ArnaudMoncondhuy\Synapse\Agent\Text;
use ArnaudMoncondhuy\Synapse\CeilingReached;
use ArnaudMoncondhuy\Synapse\Conversation\AnswerFailed;
use ArnaudMoncondhuy\Synapse\NoAbleModel;
use ArnaudMoncondhuy\Synapse\NoSettings;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Une réponse donnée en direct au navigateur, en événements envoyés par le serveur.
 *
 * Quatre événements, chacun avec ses données en JSON : `step` (`label`, `tool`) pendant que
 * l'assistant travaille, `text` (`text`) pour chaque morceau de la réponse — avec `fresh`, il remplace
 * tout le texte reçu avant lui —, `done` à la fin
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

    public const string NOT_ABLE = 'Aucun modèle réglé ici ne peut traiter ce message : il en faudrait un qui %s.';

    public const string FAILED = 'L\'assistant n\'a pas pu répondre. Réessayez dans un instant.';

    /**
     * @param \Generator<int, object, mixed, Answer>        $live les événements que la personne ne lit pas sont passés
     * @param (\Closure(Answer): array<string, mixed>)|null $done ce que l'application ajoute à l'événement de fin
     */
    public static function of(\Generator $live, ?\Closure $done = null, LoggerInterface $logger = new NullLogger(), ?Pulse $pulse = null): StreamedResponse
    {
        return self::stream(
            $live,
            $done,
            $logger,
            $pulse,
            static function (string $event, array $data): void {
                self::write('event: '.$event."\n".'data: '.self::json($data)."\n\n");
            },
            static function (): void {
                self::write(": ping\n\n");
            },
            'text/event-stream',
        );
    }

    /**
     * La même réponse, une ligne JSON par événement, pour une application qui n'a pas de navigateur.
     *
     * Chaque ligne porte son `type` (`step`, `text`, `done`, `error`) à côté des mêmes données ;
     * pendant un long silence, une ligne `{"type":"ping"}` dit que la réponse se fait encore.
     *
     * @param \Generator<int, object, mixed, Answer>        $live
     * @param (\Closure(Answer): array<string, mixed>)|null $done ce que l'application ajoute à la ligne de fin
     */
    public static function lines(\Generator $live, ?\Closure $done = null, LoggerInterface $logger = new NullLogger(), ?Pulse $pulse = null): StreamedResponse
    {
        return self::stream(
            $live,
            $done,
            $logger,
            $pulse,
            static function (string $event, array $data): void {
                self::write(self::json(['type' => $event] + $data)."\n");
            },
            static function (): void {
                self::write(self::json(['type' => 'ping'])."\n");
            },
            'application/x-ndjson',
        );
    }

    /**
     * @param \Generator<int, object, mixed, Answer>        $live
     * @param (\Closure(Answer): array<string, mixed>)|null $done
     * @param \Closure(string, array<string, mixed>): void  $send
     * @param \Closure(): void                              $ping
     */
    private static function stream(\Generator $live, ?\Closure $done, LoggerInterface $logger, ?Pulse $pulse, \Closure $send, \Closure $ping, string $type): StreamedResponse
    {
        return new StreamedResponse(static function () use ($live, $done, $logger, $pulse, $send, $ping): void {
            ignore_user_abort(true);
            $pulse?->watch($ping);

            try {
                foreach ($live as $event) {
                    match (true) {
                        $event instanceof Step => $send('step', ['label' => $event->label, 'tool' => $event->tool]),
                        $event instanceof Text => $send('text', ['text' => $event->text] + ($event->fresh ? ['fresh' => true] : [])),
                        default => null,
                    };
                }

                $answer = $live->getReturn();
                $send('done', [
                    'ending' => $answer->ending->value,
                    'text' => $answer->text(),
                    'pending' => array_map(static fn (PendingGesture $gesture): array => ['id' => $gesture->id(), 'description' => $gesture->description], $answer->pending),
                    'made' => \count($answer->made),
                ] + (null === $done ? [] : $done($answer)));
            } catch (\Throwable $failure) {
                if (!$failure instanceof CeilingReached && !$failure instanceof NoSettings && !$failure instanceof AnswerFailed) {
                    $logger->error('Une réponse en direct a échoué.', ['exception' => $failure::class, 'code' => $failure->getCode()]);
                }

                $send('error', ['message' => self::sentence($failure)]);
            } finally {
                $pulse?->forget();
            }
        }, 200, [
            'Content-Type' => $type,
            'Cache-Control' => 'no-cache',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    public static function sentence(\Throwable $failure): string
    {
        return match (true) {
            $failure instanceof NoSettings => self::NOT_READY,
            $failure instanceof CeilingReached => self::SPENT,
            $failure instanceof NoAbleModel => \sprintf(self::NOT_ABLE, implode(', ', $failure->needs)),
            $failure instanceof AnswerFailed => $failure->getMessage(),
            default => self::FAILED,
        };
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function json(array $data): string
    {
        return (string) json_encode($data, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_INVALID_UTF8_SUBSTITUTE);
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
