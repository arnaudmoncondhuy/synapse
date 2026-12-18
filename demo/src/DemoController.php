<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Demo;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Twig\Environment;

final readonly class DemoController
{
    public function __construct(private Environment $twig)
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
}
