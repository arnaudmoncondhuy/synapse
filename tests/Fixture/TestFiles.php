<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture;

use ArnaudMoncondhuy\Synapse\FileReference;
use ArnaudMoncondhuy\Synapse\ReferencedFile;
use ArnaudMoncondhuy\Synapse\ReferencedFiles;

/**
 * Les fichiers d'une application de test : une fiche, que seule Anne peut lire.
 */
final class TestFiles implements ReferencedFiles
{
    /** @var list<array{string, ?string}> qui a demandé quel fichier, au nom de quel compte */
    public array $opened = [];

    public bool $withdrawn = false;

    public function offered(?string $account, ?string $subject): array
    {
        return [new FileReference('fiche:1', 'Fiche 1.txt', 'text/plain')];
    }

    public function open(string $reference, ?string $account): ?ReferencedFile
    {
        $this->opened[] = [$reference, $account];

        return 'fiche:1' === $reference && 'anne' === $account && !$this->withdrawn ? new ReferencedFile('Fiche 1.txt', 'text/plain', 'Le client préfère être appelé le matin.') : null;
    }

    public function url(string $reference): ?string
    {
        return 'fiche:1' === $reference ? '/fichiers/'.$reference : null;
    }
}
