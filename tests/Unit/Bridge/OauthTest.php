<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit\Bridge;

use ArnaudMoncondhuy\Synapse\Bridge\Oauth\ConnectorCallbacks;
use ArnaudMoncondhuy\Synapse\Bridge\Oauth\ConsentListener;
use ArnaudMoncondhuy\Synapse\Bridge\Oauth\MetadataController;
use ArnaudMoncondhuy\Synapse\Bridge\Oauth\RegistrationController;
use ArnaudMoncondhuy\Synapse\Bridge\Oauth\TokenAuthenticator;
use League\Bundle\OAuth2ServerBundle\Event\AuthorizationRequestResolveEvent;
use League\Bundle\OAuth2ServerBundle\Manager\InMemory\ClientManager;
use League\Bundle\OAuth2ServerBundle\Model\Client;
use League\Bundle\OAuth2ServerBundle\ValueObject\RedirectUri;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\RequestTypes\AuthorizationRequest;
use League\OAuth2\Server\ResourceServer;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\PasswordHasher\Hasher\NativePasswordHasher;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\Loader\PhpFileLoader;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Core\User\InMemoryUserProvider;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\Loader\ChainLoader;
use Twig\Loader\FilesystemLoader;

final class OauthTest extends TestCase
{
    public const string CLAUDE = 'https://claude.ai/api/mcp/auth_callback';

    public function testOnlyAClientReturningToAnAdmittedAddressRegistersAndItsSecretIsKeptHashed(): void
    {
        $clients = new ClientManager(new EventDispatcher());
        $registration = $this->registration($clients, 10);

        $refused = $registration->register(self::posted(['redirect_uris' => ['https://ailleurs.example/retour']]));
        $mixed = $registration->register(self::posted(['redirect_uris' => [self::CLAUDE, 'https://ailleurs.example/retour']]));
        $accepted = $registration->register(self::posted(['redirect_uris' => [self::CLAUDE], 'client_name' => 'Claude', 'grant_types' => ['authorization_code', 'password']]));

        self::assertSame([400, 400, 201], [$refused->getStatusCode(), $mixed->getStatusCode(), $accepted->getStatusCode()]);
        $told = json_decode((string) $accepted->getContent(), true);
        self::assertIsArray($told);
        self::assertSame(['authorization_code'], $told['grant_types'], 'aucune autorisation au-delà de ce que le paquet sait faire');
        $kept = $clients->find($told['client_id']);
        self::assertNotNull($kept);
        self::assertNotSame($told['client_secret'], $kept->getSecret(), 'le secret se garde haché');
        self::assertTrue(new NativePasswordHasher()->verify((string) $kept->getSecret(), $told['client_secret']));
        self::assertSame([self::CLAUDE], array_map(strval(...), $kept->getRedirectUris()));
        self::assertSame(['mcp'], array_map(strval(...), $kept->getScopes()));
    }

    public function testRegistrationsFromOneAddressAreBraked(): void
    {
        $registration = $this->registration(new ClientManager(new EventDispatcher()), 1);
        $body = ['redirect_uris' => [self::CLAUDE]];

        self::assertSame([201, 429], [$registration->register(self::posted($body))->getStatusCode(), $registration->register(self::posted($body))->getStatusCode()]);
    }

    public function testTheCodeLeavesOnlyAfterTheAccordOfThePersonOnAScreenThatNoPageCanFrame(): void
    {
        $requests = new RequestStack();
        $listener = new ConsentListener($requests, self::csrf(), self::twig(), new ConnectorCallbacks([self::CLAUDE]), 'Atelier du Pont', 'layout.html.twig');

        $requests->push(Request::create('/oauth/authorize?client_id=c'));
        $shown = self::event();
        $listener($shown);
        $requests->push(Request::create('/oauth/authorize?client_id=c', 'POST', ['_csrf_token' => 'bon', 'decision' => 'allow']));
        $allowed = self::event();
        $listener($allowed);
        $requests->push(Request::create('/oauth/authorize?client_id=c', 'POST', ['_csrf_token' => 'faux', 'decision' => 'allow']));
        $forged = self::event();
        $listener($forged);
        $requests->push(Request::create('/oauth/authorize?client_id=c', 'POST', ['_csrf_token' => 'bon', 'decision' => 'deny']));
        $denied = self::event();
        $listener($denied);

        $screen = $shown->getResponse();
        self::assertNotNull($screen);
        self::assertSame('DENY', $screen->headers->get('X-Frame-Options'));
        self::assertStringContainsString('Autoriser « Claude » ?', (string) $screen->getContent());
        self::assertStringContainsString('anne@exemple.fr', (string) $screen->getContent());
        self::assertTrue($allowed->getAuthorizationResolution());
        self::assertNotNull($forged->getResponse(), 'un envoi sans jeton valide remontre l\'écran');
        self::assertFalse($forged->getAuthorizationResolution());
        self::assertNull($denied->getResponse());
        self::assertFalse($denied->getAuthorizationResolution());
    }

    public function testADemandWithoutPkceOrReturningElsewhereIsRefusedWithoutAScreen(): void
    {
        $requests = new RequestStack();
        $requests->push(Request::create('/oauth/authorize', 'POST', ['_csrf_token' => 'bon', 'decision' => 'allow']));
        $listener = new ConsentListener($requests, self::csrf(), self::twig(), new ConnectorCallbacks([self::CLAUDE]), 'Atelier du Pont', 'layout.html.twig');

        $withoutPkce = self::event(challenge: null);
        $elsewhere = self::event(redirect: 'https://ailleurs.example/retour');
        $listener($withoutPkce);
        $listener($elsewhere);

        foreach ([$withoutPkce, $elsewhere] as $event) {
            self::assertFalse($event->getAuthorizationResolution());
            self::assertNull($event->getResponse());
        }
    }

    public function testTheDiscoveryDocumentsSayWhereToRegisterAskAndExchange(): void
    {
        $urls = self::urls();
        $metadata = new MetadataController($urls, ['mcp'], 'mcp');
        $request = Request::create('https://appli.example/.well-known/oauth-authorization-server');

        $server = json_decode((string) $metadata->authorizationServer($request)->getContent(), true);
        $resource = json_decode((string) $metadata->protectedResource($request)->getContent(), true);

        self::assertIsArray($server);
        self::assertIsArray($resource);
        self::assertSame('https://appli.example', $server['issuer']);
        self::assertSame('https://appli.example/oauth/register', $server['registration_endpoint']);
        self::assertSame(['S256'], $server['code_challenge_methods_supported']);
        self::assertSame('https://appli.example/mcp', $resource['resource']);
        self::assertSame('https://appli.example/.well-known/oauth-protected-resource/mcp', MetadataController::resourceMetadata($urls, 'mcp'));
    }

    public function testAnMcpCallWithoutAValidTokenIsToldWhereToAskForAnAccord(): void
    {
        $authenticator = self::authenticator(null);
        $request = Request::create('https://appli.example/mcp', 'POST');

        try {
            $authenticator->authenticate($request);
            self::fail('Un appel sans jeton ne passe pas.');
        } catch (AuthenticationException $refused) {
            $answer = $authenticator->onAuthenticationFailure($request, $refused);
        }

        self::assertSame(401, $answer->getStatusCode());
        self::assertSame('Bearer realm="Atelier du Pont", resource_metadata="https://appli.example/.well-known/oauth-protected-resource/mcp"', $answer->headers->get('WWW-Authenticate'));

        $request->headers->set('Authorization', 'Bearer faux');
        $this->expectException(AuthenticationException::class);
        $authenticator->authenticate($request);
    }

    public function testAValidTokenOpensTheAccountOfThePersonWithOnlyTheScopesTheApplicationKnows(): void
    {
        $authenticator = self::authenticator(['anne@exemple.fr', ['mcp', 'inconnue']]);
        $request = Request::create('https://appli.example/mcp', 'POST', server: ['HTTP_AUTHORIZATION' => 'Bearer bon']);

        $passport = $authenticator->authenticate($request);
        $token = $authenticator->createToken($passport, 'mcp');

        self::assertSame('anne@exemple.fr', $token->getUserIdentifier());
        self::assertSame(['mcp'], $token->getAttribute(TokenAuthenticator::SCOPES));

        $this->expectException(AuthenticationException::class);
        self::authenticator(['anne@exemple.fr', ['inconnue']])->authenticate($request);
    }

    private function registration(ClientManager $clients, int $limit): RegistrationController
    {
        return new RegistrationController(
            $clients,
            new NativePasswordHasher(),
            new RateLimiterFactory(['id' => 'test', 'policy' => 'sliding_window', 'limit' => $limit, 'interval' => '1 hour'], new InMemoryStorage()),
            new ConnectorCallbacks([self::CLAUDE, 'https://claude.com/api/mcp/auth_callback']),
            ['mcp'],
        );
    }

    /**
     * @param array<string, mixed> $body
     */
    private static function posted(array $body): Request
    {
        return Request::create('/oauth/register', 'POST', server: ['REMOTE_ADDR' => '203.0.113.7', 'CONTENT_TYPE' => 'application/json'], content: (string) json_encode($body));
    }

    private static function event(?string $challenge = 'défi', ?string $redirect = self::CLAUDE): AuthorizationRequestResolveEvent
    {
        $demand = new AuthorizationRequest();
        $demand->setClient(new class implements ClientEntityInterface {
            public function getIdentifier(): string
            {
                return 'c';
            }

            public function getName(): string
            {
                return 'Claude';
            }

            public function getRedirectUri(): string
            {
                return OauthTest::CLAUDE;
            }

            public function isConfidential(): bool
            {
                return true;
            }

            public function hasGrantType(string $grantType): bool
            {
                return true;
            }
        });
        $demand->setRedirectUri($redirect);

        if (null !== $challenge) {
            $demand->setCodeChallenge($challenge);
        }

        $client = new Client('Claude', 'c', 'secret');
        $client->setRedirectUris(new RedirectUri(self::CLAUDE));

        return new AuthorizationRequestResolveEvent($demand, [], $client, new InMemoryUser('anne@exemple.fr', null));
    }

    private static function csrf(): CsrfTokenManagerInterface
    {
        return new class implements CsrfTokenManagerInterface {
            public function getToken(string $tokenId): CsrfToken
            {
                return new CsrfToken($tokenId, 'bon');
            }

            public function refreshToken(string $tokenId): CsrfToken
            {
                return $this->getToken($tokenId);
            }

            public function removeToken(string $tokenId): ?string
            {
                return null;
            }

            public function isTokenValid(CsrfToken $token): bool
            {
                return 'bon' === $token->getValue();
            }
        };
    }

    private static function twig(): Environment
    {
        $files = new FilesystemLoader();
        $files->addPath(__DIR__.'/../../../templates', 'Synapse');

        return new Environment(new ChainLoader([new ArrayLoader(['layout.html.twig' => '{% block body %}{% endblock %}']), $files]));
    }

    private static function urls(): UrlGenerator
    {
        $routes = new PhpFileLoader(new FileLocator(__DIR__.'/../../../config/routes'))->load('oauth.php');
        $routes->add('oauth2_authorize', new Route('/oauth/authorize'));
        $routes->add('oauth2_token', new Route('/oauth/token'));
        $routes->add('mcp', new Route('/mcp'));

        return new UrlGenerator($routes, new RequestContext(host: 'appli.example', scheme: 'https'));
    }

    /**
     * @param array{string, list<string>}|null $grants le compte et les portées d'un jeton accepté
     */
    private static function authenticator(?array $grants): TokenAuthenticator
    {
        $server = new class($grants) extends ResourceServer {
            /**
             * @param array{string, list<string>}|null $grants
             */
            public function __construct(private readonly ?array $grants)
            {
            }

            public function validateAuthenticatedRequest(ServerRequestInterface $request): ServerRequestInterface
            {
                if (null === $this->grants || 'Bearer bon' !== $request->getHeaderLine('Authorization')) {
                    throw OAuthServerException::accessDenied('jeton faux');
                }

                return $request->withAttribute('oauth_user_id', $this->grants[0])->withAttribute('oauth_scopes', $this->grants[1]);
            }
        };

        return new TokenAuthenticator($server, new InMemoryUserProvider(['anne@exemple.fr' => []]), new Psr17Factory(), self::urls(), ['mcp'], 'Atelier du Pont', 'mcp');
    }
}
