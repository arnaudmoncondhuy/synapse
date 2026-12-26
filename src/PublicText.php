<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Des mots qui peuvent partir vers un moteur de recherche : rien qui désigne la personne ni où elle
 * vit. Un secret ({@see SecretMask}), une adresse ou une rue, un courriel, un lien, un numéro long,
 * une plaque, une date complète, une date de naissance ou un nom qui la désigne les en empêchent.
 *
 * Le repérage se fait sans IA, sur le serveur. Les noms qui désignent la personne (son prénom, ses
 * proches, sa ville) ne se devinent pas : l'application les donne, par {@see PrivateNames} pour les
 * appels qui passent par la porte.
 */
final class PublicText
{
    /** Une rue avec son numéro : « 12 rue des Lilas », « 3 bis, avenue… ». */
    private const string ADDRESS = '/\b\d+\s*+(?:bis|ter)?+\s*+,?+\s*+(?:rue|avenue|av|bd|boulevard|chemin|all[ée]e|impasse|route|place|quai|cours|square|lotissement|r[ée]sidence)\b/iu';

    /** Une rue sans son numéro : « rue des Lilas », « avenue de la Gare », « chemin du Moulin ». */
    private const string STREET = '/\b(?:rue|avenue|boulevard|chemin|all[ée]e|impasse|quai|lotissement|r[ée]sidence)\s+(?:du|des|de\s+la|de\s+l[\'’]|de|d[\'’])\s*\p{L}/iu';

    /** Une plaque d'immatriculation, une date complète (comme une date de naissance). */
    private const string IDENTITY = '/\b\p{Lu}{2}-?\d{3}-?\p{Lu}{2}\b|\b\d{1,2}[\/.-]\d{1,2}[\/.-]\d{2,4}\b/u';

    /** Une rue numérotée que son nom décrit d'abord : « 12 Grande Rue », « 12B vieux chemin ». Une année n'est pas un numéro. */
    private const string DESCRIBED_ADDRESS = '/\b(?!(?:19|20)\d{2}\b)\d+\s*+(?:(?:bis|ter|quater|[a-d])\b)?+\s*+,?+\s*+'
        .'(?:grande?|gde?|petite?|vieux|vieil(?:le)?|haute?|bas(?:se)?|nouveau|nouvel(?:le)?|ancien(?:ne)?|beau|belle)[\s\'’.-]+'
        .'(?:rue|avenue|av|bd|boulevard|chemin|all[ée]e|impasse|route|place|quai|cours|square|lotissement|r[ée]sidence)\b/iu';

    private const string MONTH = '(?:janvier|f[ée]vrier|mars|avril|mai|juin|juillet|ao[uû]t|septembre|octobre|novembre|d[ée]cembre|janv|f[ée]vr?|avr|juill?|sept|oct|nov|d[ée]c)(?!\p{L})';

    /**
     * Une naissance datée en toutes lettres : un jour et un mois peu après « né » ou « naissance »
     * (« née à Lyon le 12 mars 1985 »), ou un mois et son année juste après (« né en mars 1985 »).
     */
    private const string BIRTH = '/(?<!\p{L})(?:'
        .'(?:né(?:\(e\)|[·.-]?e)?(?:[·.-]?s)?(?!\p{L})(?:[^.!?]|\bste?\.){0,80}?|nee?s?\s++le\s++|naissances?(?!\p{L})[^.!?]{0,12}?)'
        .'(?<!\d)\d{1,2}(?:\s?er)?[\s-]{1,3}'.self::MONTH
        .'|(?:né(?:\(e\)|[·.-]?e)?s?\s++en\s++|date\s++de\s++naissance\s*+:?+\s*+)'.self::MONTH.'\.?\s++(?:19|20)\d{2})/iu';

    /** Un courriel ou un lien. */
    private const string CONTACT = '/@|https?:|www\./u';

    /** Un numéro de cinq chiffres ou plus, ou de huit chiffres séparés. */
    private const string NUMBER = '/\d{5,}|\d(?:[\s.-]?\d){7,}/u';

    /**
     * Un téléphone, quels que soient les signes entre ses chiffres : « 06 - 12 - 34 - 56 - 78 »,
     * « 06,12,34,56,78 », « 0475/12 34 56 », « 02/123 45 67 », « +33 6 – 12 – 34 – 56 – 78 ». Des
     * heures (« 08:30 - 12:00 ») ou des milliers (« 10 000, 20 000, 50 000 ») n'en sont pas un.
     */
    private const string PHONE = '/(?<!\d)0\d(?:[^\p{L}\p{N}:]{1,4}\d{2}){4}(?!\d)'
        .'|(?<!\d)0\d{3}(?:[^\p{L}\p{N}:]{1,4}\d{2}){3}(?!\d)'
        .'|(?<!\d)0\d{1,2}\s?\/\s?\d{3}(?:[\s.-]\d{2}){2}(?!\d)'
        .'|(?:\+|(?<![\d.,])(?<!\d\s)00)[1-9]\d{0,2}(?:[^\p{L}\p{N}:%+]{0,4}\d){8,}/u';

    /** Une suite entière de chiffres, avec tout ce qui les relie : « 06 12 34 56 78 », « 06 (2026-12-30) ». */
    private const string DIGIT_RUN = '~\+?\d(?:[\s./()_-]*+\d)*+~u';

    /** Une date (« 2026-12-30 », « 30.12.2026 », « 30-12-2026 ») ou une période de deux années (« 2026-2027 »), et rien d'autre. */
    private const string DATE_OR_YEARS = '/^(?:(?:19|20)[0-9]{2}-(?:0[1-9]|1[0-2])-(?:0[1-9]|[12][0-9]|3[01])|(?:0[1-9]|[12][0-9]|3[01])([.-])(?:0[1-9]|1[0-2])\1(?:19|20)[0-9]{2}|(?:19|20)[0-9]{2}-(?:19|20)[0-9]{2})$/D';

    /** Deux années reliées par un tiret, et rien d'autre. */
    private const string YEARS = '/^((?:19|20)[0-9]{2})-((?:19|20)[0-9]{2})$/D';

    /** Les petits mots qui ne nomment rien : un nom ne se reconnaît pas à eux. */
    private const array SMALL_WORDS = ['les', 'des', 'chez', 'mon', 'mes', 'une', 'aux', 'sur', 'pour'];

    private const string DOMAINS = 'fr|com|net|org|eu|io|be|ch|info|biz|co|top|xyz|app|dev|ly|online|site|shop';

    /**
     * Si le texte peut partir vers un moteur de recherche.
     *
     * Un nom privé fait de plusieurs mots ne bloque que s'ils y sont tous, dans n'importe quel
     * ordre ; ni les accents ni la casse ne comptent ; un mot de deux lettres ou moins ne compte pas.
     * Une période de deux années (« 2026-2027 »), la seconde après la première, n'est pas un numéro,
     * sauf quand d'autres chiffres la touchent, même à travers des séparateurs ; une date complète,
     * elle, ne part jamais.
     *
     * @param list<string> $private les noms qui désignent la personne, comme son prénom
     */
    public static function allows(string $text, array $private = []): bool
    {
        $text = trim($text);

        if ('' === $text || SecretMask::contains($text)) {
            return false;
        }

        $composed = self::composed($text);

        foreach ([self::CONTACT, self::PHONE, self::ADDRESS, self::DESCRIBED_ADDRESS, self::STREET, self::IDENTITY, self::BIRTH] as $pattern) {
            if (self::finds($pattern, $text) || self::finds($pattern, $composed)) {
                return false;
            }
        }

        if (self::finds(self::NUMBER, self::withoutPeriods($text))) {
            return false;
        }

        // Un signe invisible peut couper un mot comme en coller deux : les deux lectures comptent.
        $words = [...self::words($text), ...self::words((string) preg_replace('/\p{Cf}+/u', ' ', $text))];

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
        return self::finds('/@|https?:|www\.|\b[\p{L}\d-]+\.(?:fr|com|net|org|eu|io|info|biz)\b/iu', $text)
            || self::finds('/\d(?:[\s.-]?\d){7,}/u', self::withoutDates($text));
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
            || self::finds('~\d(?:[\s./()_-]{0,3}\d){8,}~u', $text)
            || self::finds('~\b(?:point|dot)\s*(?:'.self::DOMAINS.')\b|\s\.(?:'.self::DOMAINS.')\b~iu', $text)
            || self::finds('~[(\[]\s*(?:at|arobase)\s*[)\]]|\barobase\b~iu', $text);
    }

    /**
     * Si le motif se trouve dans le texte. Un texte que le motif ne peut pas lire (un octet mal
     * encodé, une suite démesurée) compte comme s'il le portait : dans le doute, rien ne part.
     */
    private static function finds(string $pattern, string $text): bool
    {
        return 0 !== preg_match($pattern, $text);
    }

    /** Le texte sans ses signes invisibles, chaque accent réuni à sa lettre. */
    private static function composed(string $text): string
    {
        $visible = preg_replace('/\p{Cf}+/u', '', $text) ?? $text;
        $composed = \Normalizer::normalize($visible, \Normalizer::FORM_C);

        return false === $composed ? $visible : $composed;
    }

    /**
     * Le texte sans les dates ni les périodes de deux années que rien ne relie à d'autres chiffres.
     */
    private static function withoutDates(string $text): string
    {
        return preg_replace_callback(self::DIGIT_RUN, static fn (array $run): string => 1 === preg_match(self::DATE_OR_YEARS, $run[0]) ? '' : $run[0], $text) ?? $text;
    }

    /**
     * Le texte sans les périodes de deux années, la seconde après la première, que rien ne relie à
     * d'autres chiffres.
     */
    private static function withoutPeriods(string $text): string
    {
        return preg_replace_callback(self::DIGIT_RUN, static fn (array $run): string => 1 === preg_match(self::YEARS, $run[0], $years) && $years[1] < $years[2] ? '' : $run[0], $text) ?? $text;
    }

    /**
     * Les mots d'un texte, sans accents ni majuscules ({@see MemoryWords::fold()}), sans les petits
     * mots qui ne nomment rien. Un accent écrit à part de sa lettre et un signe invisible ne coupent
     * pas un mot.
     *
     * @return list<string>
     */
    private static function words(string $text): array
    {
        $text = preg_replace('/[\p{Mn}\p{Cf}]+/u', '', $text) ?? $text;
        $words = array_map(MemoryWords::fold(...), preg_split('/[^\p{L}\p{N}]+/u', $text, -1, \PREG_SPLIT_NO_EMPTY) ?: []);

        return array_values(array_unique(array_filter($words, static fn (string $word): bool => mb_strlen($word) > 2 && !\in_array($word, self::SMALL_WORDS, true))));
    }
}
