<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Web;

use ArnaudMoncondhuy\Synapse\ChatSetup;
use ArnaudMoncondhuy\Synapse\Feature;
use ArnaudMoncondhuy\Synapse\Features;
use ArnaudMoncondhuy\Synapse\Memories;
use ArnaudMoncondhuy\Synapse\Memory;
use ArnaudMoncondhuy\Synapse\MemoryOrigin;
use ArnaudMoncondhuy\Synapse\MemoryScope;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Uid\Uuid;
use Twig\Environment;

/**
 * Ce que l'assistant a retenu pour la personne : ses notes, et celles qu'elle a retenues pour un
 * sujet. Elle en écrit, et en efface ; une note ne se modifie pas, elle se réécrit.
 *
 * Une application sans comptes, ou qui n'offre pas la mémoire, n'a pas cette page.
 */
final readonly class MemoryController
{
    public const string TOKEN = 'synapse_memory';

    /**
     * @param string $layout le gabarit que la page étend
     */
    public function __construct(
        private ?Memories $memories,
        private Features $features,
        private ChatSetup $setup,
        private ClockInterface $clock,
        private Environment $twig,
        private CsrfTokenManagerInterface $tokens,
        private UrlGeneratorInterface $urls,
        private string $layout,
    ) {
    }

    public function page(Request $request): Response
    {
        [$memories, $account] = $this->opened();

        return new Response($this->twig->render('@Synapse/memory/page.html.twig', [
            'synapse_layout' => $this->layout,
            'done' => $request->query->getString('fait'),
            'enabled' => $this->features->enabled(Feature::Memory, $account),
            'max_length' => Memory::MAX_LENGTH,
            'memories' => array_map(static fn (Memory $memory): array => [
                'id' => $memory->id,
                'text' => $memory->text,
                'scope' => $memory->scope->label(),
                'subject' => $memory->subject,
                'origin' => $memory->origin->label(),
                'at' => $memory->at,
            ], $memories->of($account)),
            'token' => $this->tokens->getToken(self::TOKEN)->getValue(),
        ]));
    }

    public function write(Request $request): Response
    {
        [$memories, $account] = $this->opened();
        $this->checkToken($request);
        $text = Memory::textOf($request->request->getString('text'));

        if ('' !== $text) {
            $memories->add(new Memory(Uuid::v7()->toRfc4122(), MemoryScope::Person, $account, null, $text, MemoryOrigin::Typed, $account, $this->clock->now()));
        }

        return new RedirectResponse($this->urls->generate('synapse_chat_memory', ['fait' => '' === $text ? 'vide' : 'retenu']));
    }

    public function forget(Request $request, string $id): Response
    {
        [$memories, $account] = $this->opened();
        $this->checkToken($request);

        if (!$memories->forget($id, $account)) {
            throw new NotFoundHttpException();
        }

        return new RedirectResponse($this->urls->generate('synapse_chat_memory', ['fait' => 'oublie']));
    }

    /**
     * @return array{Memories, string}
     */
    private function opened(): array
    {
        $account = $this->setup->account();

        if (null === $this->memories || null === $account) {
            throw new NotFoundHttpException();
        }

        return [$this->memories, $account];
    }

    private function checkToken(Request $request): void
    {
        if (!$this->tokens->isTokenValid(new CsrfToken(self::TOKEN, $request->request->getString('_token')))) {
            throw new AccessDeniedHttpException('La page a expiré : rechargez-la, puis recommencez.');
        }
    }
}
