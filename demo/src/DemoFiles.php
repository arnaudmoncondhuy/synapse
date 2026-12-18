<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Demo;

use ArnaudMoncondhuy\Synapse\FileReference;
use ArnaudMoncondhuy\Synapse\ReferencedFile;
use ArnaudMoncondhuy\Synapse\ReferencedFiles;

/**
 * Les fichiers que la démo laisse citer : la fiche de chaque réparation, et un bon
 * d'intervention retiré depuis, pour voir ce que dit l'assistant d'un fichier qu'il ne peut plus
 * lire.
 */
final class DemoFiles implements ReferencedFiles
{
    private const string GONE = 'bon:2026-118';

    public function offered(?string $account, ?string $subject): array
    {
        $files = [];

        foreach (Workshop::REPAIRS as $reference => $repair) {
            $files[] = new FileReference('fiche:'.$reference, \sprintf('Fiche %s — %s.txt', $reference, $repair['appareil']), 'text/plain');
        }

        $files[] = new FileReference(self::GONE, 'Bon d\'intervention du 2 décembre.txt', 'text/plain');

        return $files;
    }

    public function open(string $reference, ?string $account): ?ReferencedFile
    {
        $card = str_starts_with($reference, 'fiche:') ? Workshop::card(substr($reference, 6)) : null;

        return null === $card ? null : new ReferencedFile(\sprintf('Fiche %s.txt', substr($reference, 6)), 'text/plain', $card);
    }

    public function url(string $reference): ?string
    {
        return null;
    }
}
