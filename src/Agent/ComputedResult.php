<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Agent;

use Symfony\AI\Platform\Message\Content\File;

/**
 * Ce qu'un calcul répond : ce qu'il dit au modèle, et les fichiers qu'il a produits.
 *
 * Le texte se rend dans le cadre d'un texte venu du dehors dès qu'une donnée du dehors a pu y
 * entrer : le calcul a reçu un fichier, ou la réponse a déjà lu un texte venu du dehors, que le
 * modèle a pu y recopier. Un calcul fait sur les seuls mots de la conversation se rend tel quel.
 *
 * Le modèle ne reçoit que le nom des fichiers. La conversation les garde comme pièces jointes du
 * message de l'outil ; hors d'une conversation, ils se lisent dans les métadonnées de ce message
 * ({@see FILES}).
 */
final readonly class ComputedResult
{
    /** La clé des fichiers, une liste de {@see File}, dans les métadonnées du message de l'outil. */
    public const string FILES = 'synapse.files';

    /**
     * @param string     $intro   ce que l'outil dit du calcul, sans rien qui en vienne
     * @param string     $text    ce que le calcul a rendu
     * @param list<File> $files   les fichiers produits
     * @param bool       $outside vrai quand le calcul a lu une donnée venue du dehors
     */
    public function __construct(
        public string $intro,
        public string $text = '',
        public array $files = [],
        public bool $outside = false,
    ) {
    }

    /**
     * Ce que le message de l'outil garde sans que le modèle le lise.
     *
     * @return array<string, mixed>
     */
    public function kept(): array
    {
        return [] === $this->files ? [] : [self::FILES => $this->files];
    }

    /**
     * @param bool $outside vrai quand la réponse a déjà lu un texte venu du dehors
     */
    public function told(bool $outside = false): string
    {
        return match (true) {
            '' === $this->text => $this->intro,
            $this->outside || $outside => new OutsideText($this->text, $this->intro, contacts: true)->told(),
            default => $this->intro."\n\n".$this->text,
        };
    }
}
