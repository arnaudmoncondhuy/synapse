<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Web;

use ArnaudMoncondhuy\Synapse\Agent\PendingGesture;
use ArnaudMoncondhuy\Synapse\ChatOpening;
use ArnaudMoncondhuy\Synapse\Conversation;
use ArnaudMoncondhuy\Synapse\Conversation\ChatFiles;

/**
 * Tout ce qu'une fenêtre de discussion montre, prêt pour les éléments qui la dessinent.
 *
 * Un fil absent est une discussion qui n'a pas commencé : le premier message l'ouvrira.
 */
final readonly class ChatView
{
    /**
     * @param list<Conversation>                                                         $conversations     les fils du compte sur ce sujet, le plus récent d'abord
     * @param list<Bubble>                                                               $bubbles
     * @param list<PendingGesture>                                                       $pending           les gestes qui attendent l'accord de la personne
     * @param bool                                                                       $more              d'autres fils que ceux de la liste attendent sur la page de tous les fils
     * @param bool                                                                       $answering         une réponse se fait dans ce fil, ailleurs que sur cette page
     * @param bool                                                                       $unanswered        la réponse au dernier message de la personne a manqué
     * @param list<ChatOpening>                                                          $openings          les pistes d'une discussion qui n'a pas commencé
     * @param \DateTimeImmutable|null                                                    $now               l'heure de la page, qui range les fils par période
     * @param list<string>                                                               $abilities         ce que l'assistant peut faire ici, dit à la personne
     * @param list<PaceChoice>                                                           $paces             les allures à choisir, ou rien quand il n'y a pas à choisir
     * @param bool                                                                       $voice             la personne peut dicter, et entendre la réponse
     * @param bool                                                                       $voiceConversation le micro se rouvre après chaque réponse lue
     * @param list<array{reference: string, name: string, format: string, url: ?string}> $references        les fichiers de l'application que la personne peut citer ici
     * @param list<string>                                                               $accepted          les types de fichiers qu'elle peut joindre ; vide, ceux que le paquet admet d'office
     * @param bool                                                                       $whileAnswering    elle peut écrire pendant qu'une réponse se fait
     */
    public function __construct(
        public ?string $subject,
        public ?Conversation $conversation,
        public array $conversations,
        public array $bubbles,
        public array $pending,
        public bool $more = false,
        public bool $answering = false,
        public bool $unanswered = false,
        public array $openings = [],
        public ?\DateTimeImmutable $now = null,
        public array $abilities = [],
        public array $paces = [],
        public bool $voice = false,
        public bool $voiceConversation = false,
        public array $references = [],
        public array $accepted = [],
        public bool $whileAnswering = false,
    ) {
    }

    /**
     * Les fils rangés par période de leur dernier échange : aujourd'hui, hier, les sept derniers
     * jours, les trente derniers, puis plus ancien. Une période sans fil n'apparaît pas.
     *
     * @return list<array{label: string, conversations: list<Conversation>}>
     */
    public function periods(): array
    {
        $today = ($this->now ?? new \DateTimeImmutable())->setTime(0, 0);
        $bounds = [
            'Aujourd\'hui' => $today,
            'Hier' => $today->modify('-1 day'),
            'Les sept derniers jours' => $today->modify('-7 days'),
            'Les trente derniers jours' => $today->modify('-30 days'),
            'Plus ancien' => null,
        ];
        $periods = [];

        foreach ($this->conversations as $conversation) {
            foreach ($bounds as $label => $since) {
                if (null === $since || $conversation->lastActiveAt->setTimezone($today->getTimezone()) >= $since) {
                    $periods[$label][] = $conversation;

                    break;
                }
            }
        }

        return array_map(static fn (string $label, array $conversations): array => ['label' => $label, 'conversations' => $conversations], array_keys($periods), array_values($periods));
    }

    /**
     * Les types à proposer dans le choix d'un fichier ; vide quand tous le sont.
     */
    public function choosable(): string
    {
        $accepted = [] === $this->accepted ? new ChatFiles()->accepted() : $this->accepted;

        return \in_array(ChatFiles::ANY, $accepted, true) ? '' : implode(',', $accepted);
    }

    /**
     * Si d'autres fichiers que les images et les PDF se joignent ici.
     */
    public function acceptsMore(): bool
    {
        return [] !== array_diff($this->accepted, new ChatFiles()->accepted());
    }

    /**
     * Ce que l'assistant était en train de faire quand la page a été servie, ou nul.
     */
    public function doing(): ?string
    {
        return $this->answering ? $this->conversation?->doing : null;
    }

    public function title(): string
    {
        return null === $this->conversation ? '' : $this->conversation->title;
    }
}
