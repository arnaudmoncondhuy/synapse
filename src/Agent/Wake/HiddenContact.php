<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Agent\Wake;

use ArnaudMoncondhuy\Synapse\PublicText;

/**
 * De quoi joindre quelqu'un dans ce qu'une réflexion redit après un premier contact refusé : elle
 * sait alors ce qui se cherche, et peut le déguiser. Une date, une heure ou des milliers ne
 * comptent pas comme les chiffres d'un numéro.
 *
 * @internal
 */
final class HiddenContact
{
    /** Une heure, une date au jour près ou un nombre en milliers que rien ne relie à d'autres chiffres, et « un point info ». */
    private const array INNOCENT = [
        '~(?<![\d:])(?:[01]?\d|2[0-3]):[0-5]\d(?::[0-5]\d)?(?![\d:])~u',
        '~(?<!\d)(?<!\d[/.-])(?:0?[1-9]|[12]\d|3[01])([/.-])(?:0?[1-9]|1[0-2])\1(?:19|20)\d{2}(?![/.-]?\d)~u',
        '~(?<!\d)(?<!\d[/.-])(?:19|20)\d{2}-(?:0[1-9]|1[0-2])-(?:0[1-9]|[12]\d|3[01])(?![/.-]?\d)~u',
        '~(?<!\d)(?<!\d[\s.])[1-9]\d{0,2}(?:[\s.]\d{3})+(?![\s.]?\d)~u',
        '~(?:^|(?<=[.!?:]\s)|(?<=\b(?:un|le|ce|du|au|de)\s)|(?<=\bpetit\s))point\s+(?:info|com|co|top)\b~iu',
    ];

    private const string DOMAINS = '(?:fr|com|net|org|eu|io|be|ch|info|biz|co|top|xyz|app|dev|ly|online|site|shop)\b';

    /** Ce que {@see PublicText::disguisedContact()} ne voit pas. */
    private const array CONTACTS = [
        // Les paires d'un téléphone séparées toujours du même signe.
        '~(?<!\d)0\d([^\p{L}\p{N}]{1,4})\d{2}(?:\1\d{2}){3}(?!\d)~u',
        '~(?<!\d)0\d{3}([^\p{L}\p{N}]{1,4})\d{2}(?:\1\d{2}){2}(?!\d)~u',
        '~(?:\+|(?<!\d)00)\s?[1-9]\d{0,2}(?:[^\p{L}\p{N}%€$+]{0,4}\d){8,}~u',
        // Une adresse web, collée, détachée ou au point entre parenthèses.
        '~[\p{L}\d-](?:\.|\s+\.\s*)'.self::DOMAINS.'~iu',
        '~[\p{L}\d-]\.\s+(?:fr|com|org)\b~iu',
        '~[(\[]\s*(?:point|dot|\.)\s*[)\]]\s*'.self::DOMAINS.'~iu',
    ];

    private const string UUID = '~\b[\da-f]{8}-(?:[\da-f]{4}-){3}[\da-f]{12}\b~i';

    /** Le moment où un mot gardé sonne : « 15:00 », « 2026-12-30 15:00 ». */
    private const string MOMENT = '~^(?:\d{4}-\d{2}-\d{2}[ T])?\d{1,2}:\d{2}$~D';

    public static function in(string $text): bool
    {
        $visible = preg_replace('/\p{Cf}+/u', '', $text);

        // Un signe invisible coupe une adresse ou la colle au mot d'après : le texte se regarde avec et sans.
        // Celui qui ne se lit pas compte comme s'il en portait un.
        if (null === $visible || PublicText::asksToContact($visible) || PublicText::asksToContact($text)) {
            return true;
        }

        $bare = preg_replace(self::INNOCENT, 'x', $visible);

        return null === $bare || PublicText::disguisedContact($bare) || array_any(self::CONTACTS, static fn (string $contact): bool => 0 !== preg_match($contact, $bare));
    }

    /**
     * La décision, sans ce qui porte un contact à côté de la parole elle-même : sa raison, les
     * choses dont elle parle, le lieu ou le moment qu'elle attend. L'identifiant d'une chose ou d'un
     * lieu n'est pas un numéro ; dans la raison, rien ne l'en distingue.
     *
     * @param array<mixed> $decision
     *
     * @return array<mixed>
     */
    public static function removedAround(array $decision): array
    {
        $clean = static fn (mixed $value): mixed => \is_string($value) && self::in((string) preg_replace(self::UUID, '', $value)) ? '' : $value;

        if (\is_string($decision['why'] ?? null) && self::in($decision['why'])) {
            $decision['why'] = '';
        }

        foreach (['about', 'leaving'] as $field) {
            if (isset($decision[$field])) {
                $decision[$field] = \is_array($decision[$field]) ? array_map($clean, $decision[$field]) : $clean($decision[$field]);
            }
        }

        if (\is_string($decision['at'] ?? null) && 1 !== preg_match(self::MOMENT, trim($decision['at']))) {
            $decision['at'] = '';
        }

        return $decision;
    }
}
