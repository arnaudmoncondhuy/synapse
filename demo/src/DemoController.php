<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Demo;

use Symfony\Component\HttpFoundation\Response;
use Twig\Environment;

final readonly class DemoController
{
    public function __construct(private Environment $twig)
    {
    }

    public function home(): Response
    {
        return new Response($this->twig->render('home.html.twig'));
    }

    public function record(): Response
    {
        return new Response($this->twig->render('record.html.twig'));
    }
}
