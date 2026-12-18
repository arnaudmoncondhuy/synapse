<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Oauth;

use League\Bundle\OAuth2ServerBundle\Event\AuthorizationRequestResolveEvent;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Twig\Environment;

/**
 * L'accord d'une personne connectée à un client du serveur MCP.
 *
 * Une demande sans défi PKCE, ou dont l'adresse de retour n'est pas admise, est refusée
 * d'office. Les autres montrent l'écran d'accord, renvoyé en POST à la même adresse : le code ne
 * part qu'à ce renvoi, avec « Autoriser » et un jeton CSRF valide. L'écran ne s'ouvre dans le
 * cadre d'aucune autre page.
 */
final readonly class ConsentListener
{
    public const string TOKEN = 'synapse_oauth_consent';

    /**
     * @param string $application le nom de l'application, tel que la personne le connaît
     * @param string $layout      le gabarit que l'écran étend
     */
    public function __construct(
        private RequestStack $requests,
        private CsrfTokenManagerInterface $csrf,
        private Environment $twig,
        private ConnectorCallbacks $callbacks,
        private string $application,
        private string $layout,
    ) {
    }

    public function __invoke(AuthorizationRequestResolveEvent $event): void
    {
        $targets = null !== $event->getRedirectUri() ? [$event->getRedirectUri()] : array_map(strval(...), $event->getClient()->getRedirectUris());

        if (null === $event->getCodeChallenge() || !$this->callbacks->allowsAll($targets)) {
            $event->resolveAuthorization(AuthorizationRequestResolveEvent::AUTHORIZATION_DENIED);

            return;
        }

        $request = $this->requests->getCurrentRequest();

        if (null !== $request && $request->isMethod('POST') && $this->csrf->isTokenValid(new CsrfToken(self::TOKEN, $request->request->getString('_csrf_token')))) {
            $event->resolveAuthorization('allow' === $request->request->getString('decision'));

            return;
        }

        $screen = new Response($this->twig->render('@Synapse/oauth/consent.html.twig', [
            'synapse_layout' => $this->layout,
            'action' => $request?->getRequestUri() ?? '',
            'application' => $this->application,
            'client' => $event->getClient()->getName(),
            'account' => $event->getUser()->getUserIdentifier(),
            'token' => $this->csrf->getToken(self::TOKEN)->getValue(),
        ]));
        $screen->headers->set('X-Frame-Options', 'DENY');
        $screen->headers->set('Content-Security-Policy', "frame-ancestors 'none'");
        $event->setResponse($screen);
    }
}
