<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Agent;

use ArnaudMoncondhuy\Synapse\SecretMask;
use Symfony\AI\Platform\Message\Content\File;

/**
 * Ce que l'assistant de lecture ({@see PageReader}) rapporte d'une page : son compte rendu, que le
 * modèle lit comme un texte venu du dehors, et ce que seule la personne voit.
 *
 * La conversation garde l'image comme pièce jointe du message de l'outil, et les étapes, l'adresse et
 * le titre à côté ; hors d'une conversation, ils se lisent dans les métadonnées de ce message
 * ({@see ComputedResult::FILES}, {@see DETAILS}).
 */
final readonly class ReadPage
{
    /** La clé de {@see details()} dans les métadonnées du message de l'outil. */
    public const string DETAILS = 'synapse.page';

    /**
     * @param string       $intro    ce que l'outil dit de la lecture, sans rien qui vienne de la page
     * @param string       $report   ce que l'assistant de lecture a répondu ; vide quand le site refuse
     * @param list<string> $steps    ce qu'il a fait, étape par étape, en mots simples
     * @param string       $address  l'adresse de la dernière page lue
     * @param File|null    $image    ce que cette page montrait
     * @param bool         $contacts vrai pour laisser au modèle les courriels et les téléphones du compte rendu
     */
    public function __construct(
        public string $intro,
        public string $report,
        public array $steps,
        public string $address,
        public string $title = '',
        public ?File $image = null,
        public bool $contacts = false,
    ) {
    }

    public function told(): string
    {
        if ('' === $this->report) {
            return new OutsideText('Page refusée : '.$this->address, $this->intro, contacts: true)->told();
        }

        // L'adresse garde ses chiffres : elle se cite telle quelle.
        $report = $this->contacts ? $this->report : SecretMask::hideContacts($this->report);

        return new OutsideText($report."\n\nPage lue : ".$this->address, $this->intro, contacts: true)->told();
    }

    /**
     * @return array{steps: list<string>, url: string, title: string}
     */
    public function details(): array
    {
        return ['steps' => $this->steps, 'url' => $this->address, 'title' => $this->title];
    }

    /**
     * Ce que le message de l'outil garde sans que le modèle le lise.
     *
     * @return array<string, mixed>
     */
    public function kept(): array
    {
        return [self::DETAILS => $this->details()] + (null === $this->image ? [] : [ComputedResult::FILES => [$this->image]]);
    }
}
