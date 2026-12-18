<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Web;

use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Ce que les gabarits d'une application demandent pour poser une discussion dans leurs pages.
 *
 * `synapse_chat(sujet)` rend ce que les éléments montrent, ou nul quand la personne ne peut pas
 * parler de ce sujet ; `synapse_chat_token()` rend le jeton que leurs formulaires portent ;
 * `synapse_chat_trace(tour)` rend l'adresse des appels d'une réponse dans les pages de suivi, ou
 * nul quand la personne ne peut pas les ouvrir ou que l'application ne les branche pas.
 */
final class ChatExtension extends AbstractExtension
{
    /**
     * @param string|null $adminRole le rôle qui ouvre les pages de suivi ; nul, elles sont ouvertes à tous
     */
    public function __construct(
        private readonly ChatScreen $screen,
        private readonly CsrfTokenManagerInterface $tokens,
        private readonly ?UrlGeneratorInterface $urls = null,
        private readonly ?string $adminRole = null,
        private readonly ?AuthorizationCheckerInterface $authorization = null,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('synapse_chat', $this->screen->view(...)),
            new TwigFunction('synapse_chat_token', fn (): string => $this->tokens->getToken(ChatController::TOKEN)->getValue()),
            new TwigFunction('synapse_chat_trace', $this->trace(...)),
        ];
    }

    public function trace(?string $run): ?string
    {
        if (null === $run || '' === $run || null === $this->urls) {
            return null;
        }

        if (null !== $this->adminRole && (null === $this->authorization || !$this->authorization->isGranted($this->adminRole))) {
            return null;
        }

        try {
            return $this->urls->generate('synapse_admin_calls', ['vue' => 'reponses', 'reponse' => $run]);
        } catch (RouteNotFoundException) {
            return null;
        }
    }
}
