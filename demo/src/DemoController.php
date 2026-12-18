<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Demo;

use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Twig\Environment;

final readonly class DemoController
{
    public function __construct(private Environment $twig, private DemoImages $images)
    {
    }

    public function home(): Response
    {
        return new Response($this->twig->render('home.html.twig', ['workshop' => Workshop::NAME]));
    }

    public function repairs(): Response
    {
        return new Response($this->twig->render('repairs.html.twig', ['workshop' => Workshop::NAME, 'repairs' => Workshop::REPAIRS]));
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
