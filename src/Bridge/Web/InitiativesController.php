<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Web;

use ArnaudMoncondhuy\Synapse\ChatSetup;
use ArnaudMoncondhuy\Synapse\Feature;
use ArnaudMoncondhuy\Synapse\Features;
use ArnaudMoncondhuy\Synapse\Initiative;
use ArnaudMoncondhuy\Synapse\InitiativeOutcome;
use ArnaudMoncondhuy\Synapse\Initiatives;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Twig\Environment;

/**
 * Ce que l'assistant a fait de lui-même pour la personne : chaque passage d'un réveil, ce qu'il
 * lui a écrit, ou pourquoi il s'est tu. Elle ne voit que les siens.
 *
 * Une application sans comptes, ou sans réveil, n'a pas cette page.
 */
final readonly class InitiativesController
{
    public const int SHOWN = 100;

    /**
     * @param string $layout le gabarit que la page étend
     */
    public function __construct(
        private Initiatives $initiatives,
        private Features $features,
        private ChatSetup $setup,
        private Environment $twig,
        private string $layout,
    ) {
    }

    public function __invoke(): Response
    {
        $account = $this->setup->account();

        if (null === $account || !\in_array(Feature::Wakes, $this->features->offered(), true)) {
            throw new NotFoundHttpException();
        }

        return new Response($this->twig->render('@Synapse/initiatives/page.html.twig', [
            'synapse_layout' => $this->layout,
            'enabled' => $this->features->enabled(Feature::Wakes, $account),
            'initiatives' => array_map(static fn (Initiative $initiative): array => [
                'wake' => $initiative->wake,
                'at' => $initiative->at,
                'outcome' => $initiative->outcome->label(),
                'tone' => match ($initiative->outcome) {
                    InitiativeOutcome::Spoke => 'info',
                    InitiativeOutcome::Braked => 'warning',
                    InitiativeOutcome::Failed => 'danger',
                    InitiativeOutcome::Silent, InitiativeOutcome::Nothing => null,
                },
                'said' => $initiative->said,
                'reason' => $initiative->reason,
            ], $this->initiatives->of($account, self::SHOWN)),
        ]));
    }
}
