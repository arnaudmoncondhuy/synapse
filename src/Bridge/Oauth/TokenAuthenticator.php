<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Oauth;

use ArnaudMoncondhuy\Synapse\Bridge\Mcp\TokenCallAgent;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\ResourceServer;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Core\User\UserProviderInterface;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;

/**
 * Authentifie un appel au serveur MCP par le jeton OAuth qu'une personne a accordé.
 *
 * Le compte du jeton devient celui de l'appel, comme une connexion au site : les outils gardent
 * les mêmes droits. Les portées accordées se posent sur le jeton de sécurité, sous {@see SCOPES} ;
 * un jeton dont aucune portée n'est connue n'ouvre rien. Le client qui l'a obtenu s'y pose aussi,
 * sous {@see TokenCallAgent::CLIENT} : c'est l'agent que suit le serveur MCP.
 *
 * Le refus est un 401 dont l'en-tête désigne les métadonnées de la ressource : c'est lui qui
 * dit au client où aller demander l'accord.
 */
final class TokenAuthenticator extends AbstractAuthenticator
{
    public const string SCOPES = 'synapse_oauth_scopes';

    /**
     * @param UserProviderInterface<\Symfony\Component\Security\Core\User\UserInterface> $users
     * @param list<string>                                                               $scopes      les portées que l'application reconnaît
     * @param string                                                                     $application le nom donné au domaine protégé
     * @param string                                                                     $resource    la route du serveur MCP
     */
    public function __construct(
        private readonly ResourceServer $server,
        private readonly UserProviderInterface $users,
        private readonly ServerRequestFactoryInterface $psr,
        private readonly UrlGeneratorInterface $urls,
        private readonly array $scopes,
        private readonly string $application,
        private readonly string $resource,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    public function supports(Request $request): bool
    {
        return Request::METHOD_OPTIONS !== $request->getMethod();
    }

    public function authenticate(Request $request): Passport
    {
        $header = (string) $request->headers->get('Authorization', '');

        if (!str_starts_with($header, 'Bearer ')) {
            throw new CustomUserMessageAuthenticationException('Jeton porteur manquant.');
        }

        try {
            $checked = $this->server->validateAuthenticatedRequest($this->psr->createServerRequest($request->getMethod(), $request->getUri())->withHeader('Authorization', $header));
        } catch (OAuthServerException $refused) {
            $this->logger->info('Jeton refusé au serveur MCP : {reason}', ['reason' => $refused->getMessage()]);

            throw new CustomUserMessageAuthenticationException('Jeton inconnu, révoqué ou expiré.');
        }

        $account = $checked->getAttribute('oauth_user_id');
        $granted = $checked->getAttribute('oauth_scopes');
        $scopes = array_values(array_intersect($this->scopes, \is_array($granted) ? $granted : []));

        if (!\is_string($account) || '' === $account || [] === $scopes) {
            throw new CustomUserMessageAuthenticationException('Jeton sans compte ou sans portée reconnue.');
        }

        $passport = new SelfValidatingPassport(new UserBadge($account, $this->users->loadUserByIdentifier(...)));
        $passport->setAttribute(self::SCOPES, $scopes);
        $client = $checked->getAttribute('oauth_client_id');
        $passport->setAttribute(TokenCallAgent::CLIENT, \is_string($client) ? $client : null);

        return $passport;
    }

    public function createToken(Passport $passport, string $firewallName): TokenInterface
    {
        $token = parent::createToken($passport, $firewallName);
        $token->setAttribute(self::SCOPES, $passport->getAttribute(self::SCOPES, []));
        $token->setAttribute(TokenCallAgent::CLIENT, $passport->getAttribute(TokenCallAgent::CLIENT));

        return $token;
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
    {
        return null;
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
    {
        $response = new JsonResponse(['error' => 'unauthorized', 'error_description' => 'Jeton porteur requis.'], Response::HTTP_UNAUTHORIZED);
        $response->headers->set('WWW-Authenticate', \sprintf(
            'Bearer realm="%s", resource_metadata="%s"',
            addcslashes($this->application, '"\\'),
            MetadataController::resourceMetadata($this->urls, $this->resource),
        ));

        return $response;
    }
}
