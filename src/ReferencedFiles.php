<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Les fichiers que l'application laisse citer dans une discussion. Le fichier reste chez elle :
 * elle dit lesquels une personne peut joindre, et les rouvre à chaque réponse.
 */
interface ReferencedFiles
{
    /**
     * Les fichiers que la personne peut joindre à un message de ce fil.
     *
     * @return list<FileReference>
     */
    public function offered(?string $account, ?string $subject): array;

    /**
     * Le fichier, s'il existe encore et que la personne a le droit de le lire ; nul sinon.
     */
    public function open(string $reference, ?string $account): ?ReferencedFile;

    /**
     * L'adresse où l'application montre le fichier, ou nulle quand elle n'en a pas.
     */
    public function url(string $reference): ?string;
}
