<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Des mots qui peuvent partir vers un moteur de recherche : rien qui désigne la personne ni où elle
 * vit. Un secret ({@see SecretMask}), une adresse ou une rue, un courriel, un lien, un numéro long,
 * une plaque, une date complète ou un nom qui la désigne les en empêchent.
 *
 * Le repérage se fait sans IA, sur le serveur. Les noms qui désignent la personne (son prénom, ses
 * proches, sa ville) ne se devinent pas : l'application les donne, par {@see PrivateNames} pour les
 * appels qui passent par la porte.
 */
final class PublicText
{
    /** Une rue avec son numéro : « 12 rue des Lilas », « 3 bis, avenue… ». */
    private const string ADDRESS = '/\b\d+\s*(?:bis|ter)?\s*,?\s*(?:rue|avenue|av|bd|boulevard|chemin|all[ée]e|impasse|route|place|quai|cours|square|lotissement|r[ée]sidence)\b/iu';

    /** Une rue sans son numéro : « rue des Lilas », « avenue de la Gare », « chemin du Moulin ». */
    private const string STREET = '/\b(?:rue|avenue|boulevard|chemin|all[ée]e|impasse|quai|lotissement|r[ée]sidence)\s+(?:du|des|de\s+la|de\s+l[\'’]|de|d[\'’])\s*\p{L}/iu';

    /** Une plaque d'immatriculation, une date complète (comme une date de naissance). */
    private const string IDENTITY = '/\b\p{Lu}{2}-?\d{3}-?\p{Lu}{2}\b|\b\d{1,2}[\/.-]\d{1,2}[\/.-]\d{2,4}\b/u';

    /** Un courriel ou un lien. */
    private const string CONTACT = '/@|https?:|www\./u';

    /** Un numéro de cinq chiffres ou plus, ou de huit chiffres séparés. */
    private const string NUMBER = '/\d{5,}|\d(?:[\s.-]?\d){7,}/u';

    /** Une suite entière de chiffres, avec tout ce qui les relie : « 06 12 34 56 78 », « 06 (2026-12-30) ». */
    private const string DIGIT_RUN = '~\+?\d(?:[\s./()_-]*+\d)*+~u';

    /** Une date (« 2026-12-30 », « 30.12.2026 », « 30-12-2026 ») ou une période de deux années (« 2026-2027 »), et rien d'autre. */
    private const string DATE_OR_YEARS = '/^(?:(?:19|20)[0-9]{2}-(?:0[1-9]|1[0-2])-(?:0[1-9]|[12][0-9]|3[01])|(?:0[1-9]|[12][0-9]|3[01])([.-])(?:0[1-9]|1[0-2])\1(?:19|20)[0-9]{2}|(?:19|20)[0-9]{2}-(?:19|20)[0-9]{2})$/D';

    /** Une période de deux années (« 2026-2027 »), et rien d'autre. */
    private const string YEARS = '/^(?:19|20)[0-9]{2}-(?:19|20)[0-9]{2}$/D';

    /** Les petits mots qui ne nomment rien : un nom ne se reconnaît pas à eux. */
    private const array SMALL_WORDS = ['les', 'des', 'chez', 'mon', 'mes', 'une', 'aux', 'sur', 'pour'];

    private const string DOMAINS = 'fr|com|net|org|eu|io|be|ch|info|biz|co|top|xyz|app|dev|ly|online|site|shop';

    /**
     * Si le texte peut partir vers un moteur de recherche.
     *
     * Un nom privé fait de plusieurs mots ne bloque que s'ils y sont tous, dans n'importe quel
     * ordre ; ni les accents ni la casse ne comptent ; un mot de deux lettres ou moins ne compte pas.
     * Une période de deux années (« 2026-2027 ») n'est pas un numéro, sauf quand d'autres chiffres la
     * touchent, même à travers des séparateurs ; une date complète, elle, ne part jamais.
     *
     * @param list<string> $private les noms qui désignent la personne, comme son prénom
     */
    public static function allows(string $text, array $private = []): bool
    {
        $text = trim($text);

        if ('' === $text || SecretMask::contains($text)) {
            return false;
        }

        foreach ([self::CONTACT, self::ADDRESS, self::STREET, self::IDENTITY] as $pattern) {
            if (1 === preg_match($pattern, $text)) {
                return false;
            }
        }

        if (1 === preg_match(self::NUMBER, self::without(self::YEARS, $text))) {
            return false;
        }

        $words = self::words($text);

        foreach ($private as $name) {
            $name = self::words($name);

            if ([] !== $name && [] === array_diff($name, $words)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Un texte trouvé sur internet qui ferait appeler, écrire ou aller quelque part : un numéro, un
     * courriel ou une adresse web. Il ne se montre pas au nom de l'assistant.
     *
     * Une date ou une période de deux années n'est pas un numéro, sauf quand d'autres chiffres la
     * touchent, même à travers des séparateurs (« 06 2026-12-30 »).
     */
    public static function asksToContact(string $text): bool
    {
        return 1 === preg_match('/@|https?:|www\.|\b[\p{L}\d-]+\.(?:fr|com|net|org|eu|io|info|biz)\b/iu', $text)
            || 1 === preg_match('/\d(?:[\s.-]?\d){7,}/u', self::without(self::DATE_OR_YEARS, $text));
    }

    /**
     * Un moyen de joindre quelqu'un, même déguisé : en plus de {@see self::asksToContact()}, neuf
     * chiffres ou plus quels que soient leurs séparateurs (« 06/12/34/56/78 »), une adresse web
     * écrite en toutes lettres ou détachée (« exemple point fr », « exemple .fr »), un courriel
     * déguisé (« (at) », « arobase »).
     */
    public static function disguisedContact(string $text): bool
    {
        return self::asksToContact($text)
            || 1 === preg_match('~\d(?:[\s./()_-]{0,3}\d){8,}~u', $text)
            || 1 === preg_match('~\b(?:point|dot)\s*(?:'.self::DOMAINS.')\b|\s\.(?:'.self::DOMAINS.')\b~iu', $text)
            || 1 === preg_match('~[(\[]\s*(?:at|arobase)\s*[)\]]|\barobase\b~iu', $text);
    }

    /**
     * Le texte sans les suites de chiffres qui ont cette forme et que rien ne relie à d'autres chiffres.
     */
    private static function without(string $shape, string $text): string
    {
        return preg_replace_callback(self::DIGIT_RUN, static fn (array $run): string => 1 === preg_match($shape, $run[0]) ? '' : $run[0], $text) ?? $text;
    }

    /**
     * Les mots d'un texte, sans accents ni majuscules ({@see MemoryWords::fold()}), sans les petits
     * mots qui ne nomment rien.
     *
     * @return list<string>
     */
    private static function words(string $text): array
    {
        $words = array_map(MemoryWords::fold(...), preg_split('/[^\p{L}\p{N}]+/u', $text, -1, \PREG_SPLIT_NO_EMPTY) ?: []);

        return array_values(array_unique(array_filter($words, static fn (string $word): bool => mb_strlen($word) > 2 && !\in_array($word, self::SMALL_WORDS, true))));
    }
}
