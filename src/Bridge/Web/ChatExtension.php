<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Web;

use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Ce que les gabarits d'une application demandent pour poser une discussion dans leurs pages.
 *
 * `synapse_chat(sujet)` rend ce que les éléments montrent, ou nul quand la personne ne peut pas
 * parler de ce sujet ; `synapse_chat_token()` rend le jeton que leurs formulaires portent.
 */
final class ChatExtension extends AbstractExtension
{
    public function __construct(
        private readonly ChatScreen $screen,
        private readonly CsrfTokenManagerInterface $tokens,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('synapse_chat', $this->screen->view(...)),
            new TwigFunction('synapse_chat_token', fn (): string => $this->tokens->getToken(ChatController::TOKEN)->getValue()),
        ];
    }
}
