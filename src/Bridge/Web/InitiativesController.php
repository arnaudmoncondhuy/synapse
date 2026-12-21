<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Web;

use ArnaudMoncondhuy\Synapse\ChatSetup;
use ArnaudMoncondhuy\Synapse\Feature;
use ArnaudMoncondhuy\Synapse\Features;
use ArnaudMoncondhuy\Synapse\Initiative;
use ArnaudMoncondhuy\Synapse\InitiativeOutcome;
use ArnaudMoncondhuy\Synapse\Initiatives;
use ArnaudMoncondhuy\Synapse\Schedule\Timing;
use ArnaudMoncondhuy\Synapse\ScheduledTask;
use ArnaudMoncondhuy\Synapse\ScheduledTasks;
use ArnaudMoncondhuy\Synapse\ScheduledTaskState;
use ArnaudMoncondhuy\Synapse\Trigger;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\NativeClock;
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
 * Ce que l'assistant a fait de lui-même pour la personne : chaque passage d'un réveil ou d'une
 * tâche qu'il a posée, ce qu'il lui a écrit, ou pourquoi il s'est tu ; et les tâches qu'il a
 * posées pour elle, qu'elle arrête d'un geste. Elle ne voit et n'arrête que les siennes.
 *
 * Une application sans comptes, ou sans réveil ni tâche posée par l'assistant, n'a pas cette page.
 */
final readonly class InitiativesController
{
    public const int SHOWN = 100;

    public const string TOKEN = 'synapse_tasks';

    /**
     * @param string $layout le gabarit que la page étend
     */
    public function __construct(
        private Initiatives $initiatives,
        private Features $features,
        private ChatSetup $setup,
        private Environment $twig,
        private string $layout,
        private ?ScheduledTasks $tasks = null,
        private ?CsrfTokenManagerInterface $tokens = null,
        private ?UrlGeneratorInterface $urls = null,
        private Timing $timing = new Timing(),
        private ClockInterface $clock = new NativeClock(),
    ) {
    }

    public function __invoke(Request $request): Response
    {
        $account = $this->account();
        $wakes = \in_array(Feature::Wakes, $this->features->offered(), true);
        $now = $this->clock->now();

        return new Response($this->twig->render('@Synapse/initiatives/page.html.twig', [
            'synapse_layout' => $this->layout,
            'wakes' => $wakes,
            'enabled' => !$wakes || $this->features->enabled(Feature::Wakes, $account),
            'tasks' => null === $this->tasks ? null : array_map(fn (ScheduledTask $task): array => [
                'id' => $task->id,
                'title' => $task->title,
                'instruction' => $task->instruction,
                'repeat' => null === $task->every ? 'une fois' : Trigger::inWords($task->every),
                'next' => null === $task->nextAt ? null : $this->timing->moment($task->nextAt, $now),
                'state' => $task->state->label(),
                'active' => ScheduledTaskState::Active === $task->state,
            ], $this->tasks->of($account, self::SHOWN)),
            'token' => $this->tokens?->getToken(self::TOKEN)->getValue(),
            'stopped' => $request->query->has('arretee'),
            'initiatives' => array_map(static fn (Initiative $initiative): array => [
                'wake' => $initiative->wake,
                'at' => $initiative->at,
                'outcome' => $initiative->outcome->label(),
                'tone' => match ($initiative->outcome) {
                    InitiativeOutcome::Spoke, InitiativeOutcome::Asked, InitiativeOutcome::Kept => 'info',
                    InitiativeOutcome::Braked => 'warning',
                    InitiativeOutcome::Failed => 'danger',
                    InitiativeOutcome::Silent, InitiativeOutcome::Held, InitiativeOutcome::Unchanged, InitiativeOutcome::Nothing => null,
                },
                'said' => $initiative->said,
                'reason' => $initiative->reason,
            ], $this->initiatives->of($account, self::SHOWN)),
        ]));
    }

    /**
     * La personne arrête une tâche que l'assistant a posée pour elle ; celle d'une autre reste
     * introuvable.
     */
    public function stop(Request $request, string $id): Response
    {
        $account = $this->account();

        if (null === $this->tasks || null === $this->tokens || null === $this->urls) {
            throw new NotFoundHttpException();
        }

        if (!$this->tokens->isTokenValid(new CsrfToken(self::TOKEN, $request->request->getString('_token')))) {
            throw new AccessDeniedHttpException(AdminController::EXPIRED);
        }

        if (!$this->tasks->stop($id, $account, $this->clock->now(), $account)) {
            throw new NotFoundHttpException();
        }

        return new RedirectResponse($this->urls->generate('synapse_chat_initiatives', ['arretee' => 1]), Response::HTTP_SEE_OTHER);
    }

    private function account(): string
    {
        $account = $this->setup->account();

        if (null === $account || (null === $this->tasks && !\in_array(Feature::Wakes, $this->features->offered(), true))) {
            throw new NotFoundHttpException();
        }

        return $account;
    }
}
