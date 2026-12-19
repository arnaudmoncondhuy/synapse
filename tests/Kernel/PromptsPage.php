<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Kernel;

use Symfony\Component\HttpFoundation\Response;
use Twig\Environment;

/**
 * Tient la place d'une page de l'application posée dans le cadre des pages de suivi.
 */
final readonly class PromptsPage
{
    public function __construct(private Environment $twig)
    {
    }

    public function __invoke(): Response
    {
        return new Response($this->twig->render('prompts.html.twig'));
    }
}
