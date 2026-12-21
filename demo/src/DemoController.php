<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Demo;

use ArnaudMoncondhuy\Synapse\CallContext;
use ArnaudMoncondhuy\Synapse\EmbeddingTask;
use ArnaudMoncondhuy\Synapse\EmbeddingText;
use ArnaudMoncondhuy\Synapse\Gateway\Gateway;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Twig\Environment;

final readonly class DemoController
{
    public function __construct(private Environment $twig, private DemoImages $images, private Gateway $gateway)
    {
    }

    public function home(): Response
    {
        return new Response($this->twig->render('home.html.twig', ['workshop' => Workshop::NAME]));
    }

    /**
     * Les réparations en cours ; avec une recherche, rangées de la plus proche à la plus lointaine
     * par le sens, d'après les empreintes que la porte rend pour chaque fiche et pour la recherche.
     */
    public function repairs(Request $request): Response
    {
        $sought = trim((string) $request->query->get('sens', ''));
        $repairs = Workshop::REPAIRS;
        $scores = [];
        $failure = null;
        $model = null;

        if ('' !== $sought) {
            try {
                $references = array_keys($repairs);
                $documents = $this->gateway->embed(DemoPurpose::Search, array_map(static fn (array $repair, string $reference): EmbeddingText => new EmbeddingText($repair['appareil'].'. '.$repair['fiche'], $reference), $repairs, $references), context: new CallContext(subject: 'recherche:reparations'));
                $query = $this->gateway->embed(DemoPurpose::Search, [mb_substr($sought, 0, 500)], EmbeddingTask::Query, $documents->dimensions());

                foreach ($references as $index => $reference) {
                    $scores[$reference] = self::closeness($documents->vectors[$index], $query->vectors[0]);
                }

                arsort($scores);
                $repairs = array_replace($scores, array_intersect_key($repairs, $scores));
                $model = $documents->model;
            } catch (\RuntimeException $error) {
                $failure = $error->getMessage();
            }
        }

        return new Response($this->twig->render('repairs.html.twig', ['workshop' => Workshop::NAME, 'repairs' => $repairs, 'sought' => $sought, 'scores' => $scores, 'failure' => $failure, 'model' => $model]));
    }

    /**
     * @param list<float> $a
     * @param list<float> $b
     */
    private static function closeness(array $a, array $b): float
    {
        $dot = 0.0;
        $na = 0.0;
        $nb = 0.0;

        foreach ($a as $index => $value) {
            $dot += $value * ($b[$index] ?? 0.0);
            $na += $value * $value;
            $nb += ($b[$index] ?? 0.0) ** 2;
        }

        return $na > 0 && $nb > 0 ? $dot / sqrt($na * $nb) : 0.0;
    }

    public function repair(string $reference): Response
    {
        $repair = Workshop::repair($reference) ?? throw new NotFoundHttpException();

        return new Response($this->twig->render('repair.html.twig', ['reference' => strtoupper($reference), 'repair' => $repair]));
    }

    public function image(string $name): Response
    {
        $path = $this->images->path($name) ?? throw new NotFoundHttpException('Cette image n\'existe pas.');
        $response = new BinaryFileResponse($path);
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Content-Security-Policy', "default-src 'none'; sandbox");
        $response->headers->set('Cache-Control', 'private, max-age=3600');

        return $response;
    }
}
