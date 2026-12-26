<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Agent;

use ArnaudMoncondhuy\Synapse\Fence;

/**
 * Le texte qu'une application a déjà tiré d'une pièce jointe, tel que le modèle le reçoit à la
 * place du fichier : la parole de la personne pour un audio, une donnée venue du dehors pour le
 * reste, qu'un autre a pu écrire.
 *
 * @internal
 */
final class ReadText
{
    /** Ce qui précède la transcription d'un audio. */
    public const string HEARD = '(Vocal « %s », transcrit :)';

    /** Ce qui précède le texte d'un autre fichier. */
    public const string READ = 'Ce que l\'application a lu du fichier « %s » :';

    /**
     * Le texte déjà lu d'une partie de message ; nul quand elle n'en porte pas.
     *
     * @param array<mixed> $part
     */
    public static function of(array $part): ?string
    {
        $read = \is_string($part['read'] ?? null) ? trim($part['read']) : '';

        return '' === $read ? null : $read;
    }

    /**
     * @param string $type le type de la partie : « audio », « image », « document » ou « file »
     */
    public static function told(string $type, string $name, string $read): string
    {
        $name = Fence::name($name);

        return 'audio' === $type
            ? \sprintf(self::HEARD, $name)."\n".$read
            : new OutsideText($read, \sprintf(self::READ, $name), contacts: true)->told();
    }
}
