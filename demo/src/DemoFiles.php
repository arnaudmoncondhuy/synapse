<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Demo;

use ArnaudMoncondhuy\Synapse\FileReference;
use ArnaudMoncondhuy\Synapse\ReferencedFile;
use ArnaudMoncondhuy\Synapse\ReferencedFiles;

/**
 * Les fichiers que la démo laisse citer : une fiche de dossier, et un compte rendu retiré depuis,
 * pour voir ce que dit l'assistant d'un fichier qu'il ne peut plus lire.
 */
final class DemoFiles implements ReferencedFiles
{
    private const array FILES = [
        'fiche:D-2026-014' => ['Fiche du dossier D-2026-014.txt', 'text/plain'],
        'compte-rendu:3' => ['Compte rendu du 2 décembre.txt', 'text/plain'],
    ];

    private const string RECORD = <<<'TXT'
        Dossier D-2026-014 — Panne d'imprimante chez Mme Martin
        Ouvert le 9 décembre 2026. Imprimante laser HP, bourrage à chaque impression recto verso.
        Diagnostic : rouleau d'entraînement usé. Pièce commandée le 11 décembre, livraison prévue le 19.
        Intervention à planifier dès réception, le matin de préférence (Mme Martin travaille l'après-midi).
        TXT;

    public function offered(?string $account, ?string $subject): array
    {
        return array_map(static fn (string $reference, array $file): FileReference => new FileReference($reference, $file[0], $file[1]), array_keys(self::FILES), self::FILES);
    }

    public function open(string $reference, ?string $account): ?ReferencedFile
    {
        return 'fiche:D-2026-014' === $reference ? new ReferencedFile(self::FILES[$reference][0], 'text/plain', self::RECORD) : null;
    }

    public function url(string $reference): ?string
    {
        return null;
    }
}
