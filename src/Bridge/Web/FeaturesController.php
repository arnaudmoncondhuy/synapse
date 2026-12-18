<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Web;

use ArnaudMoncondhuy\Synapse\ChatSetup;
use ArnaudMoncondhuy\Synapse\FeatureChoice;
use ArnaudMoncondhuy\Synapse\FeatureChoices;
use ArnaudMoncondhuy\Synapse\Features;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Twig\Environment;

/**
 * Les interrupteurs de la personne, pour les fonctions que l'admin laisse à son choix. Elle ne
 * règle que les siennes ; une fonction désactivée ou toujours activée ne s'y montre pas.
 *
 * Une application sans comptes n'a pas cette page.
 */
final readonly class FeaturesController
{
    public const string TOKEN = 'synapse_features';

    /**
     * @param string $layout le gabarit que la page étend
     */
    public function __construct(
        private Features $features,
        private FeatureChoices $choices,
        private ChatSetup $setup,
        private ClockInterface $clock,
        private Environment $twig,
        private CsrfTokenManagerInterface $tokens,
        private UrlGeneratorInterface $urls,
        private string $layout,
    ) {
    }

    public function __invoke(Request $request): Response
    {
        $account = $this->setup->account() ?? throw new NotFoundHttpException();

        if ($request->isMethod('POST')) {
            if (!$this->tokens->isTokenValid(new CsrfToken(self::TOKEN, $request->request->getString('_token')))) {
                throw new AccessDeniedHttpException('La page a expiré : rechargez-la, puis recommencez.');
            }

            $enabled = $request->request->all('enabled');

            foreach ($this->features->choosable($account) as ['feature' => $feature]) {
                $this->choices->choose(new FeatureChoice($account, $feature, '1' === ($enabled[$feature->value] ?? null), $this->clock->now()));
            }

            return new RedirectResponse($this->urls->generate('synapse_chat_features', ['enregistre' => 1]));
        }

        return new Response($this->twig->render('@Synapse/features/page.html.twig', [
            'synapse_layout' => $this->layout,
            'saved' => $request->query->has('enregistre'),
            'choosable' => array_map(static fn (array $entry): array => [
                'value' => $entry['feature']->value,
                'label' => $entry['feature']->label(),
                'description' => $entry['feature']->description(),
                'enabled' => $entry['enabled'],
            ], $this->features->choosable($account)),
            'token' => $this->tokens->getToken(self::TOKEN)->getValue(),
        ]));
    }
}
