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

    /** Un numéro de huit chiffres ou plus, collés ou séparés. */
    private const string LONG_NUMBER = '/\d(?:[\s.-]?\d){7,}/u';

    /** Une suite entière de chiffres, jusqu'à trois signes entre deux : « 0475/123456 », « (555) 123-4567 ». */
    private const string LOOSE_RUN = '~\+?\d(?:[\s./():_-]{0,3}+\d)*+~u';

    /** Une heure écrite avec un h : « 18h », « 18 h 30 ». */
    private const string HOUR = '~(?<![\d:])([01]?\d|2[0-3])\s?h\s?([0-5]\d)?(?![\d\p{L}])~iu';

    /** Une heure à deux points, qu'aucun autre chiffre ne prolonge : « 08:30 ». */
    private const string CLOCK = '(?<![\d:])(?:[01]?\d|2[0-3]):[0-5]\d(?!\d|:\d)';

    /** Une date, un mois et son année, une année ou une période de deux années. */
    private const string DAY = '(?:(?:0?[1-9]|[12]\d|3[01])(?:/(?:0?[1-9]|1[0-2])/|\.(?:0?[1-9]|1[0-2])\.|-(?:0?[1-9]|1[0-2])-)(?:19|20)\d{2}'
        .'|(?:19|20)\d{2}-(?:0[1-9]|1[0-2])-(?:0[1-9]|[12]\d|3[01])|(?:0?[1-9]|1[0-2])/(?:19|20)\d{2}|(?:19|20)\d{2}(?:-(?:19|20)\d{2})?)(?!\d)';

    /** Des dates et des heures, et rien d'autre : « 30/12/2026 18:30 », « 13:30 16:10 19:00 ». */
    private const string MOMENTS = '~^(?:'.self::CLOCK.'|'.self::DAY.')(?:(?:\s?[()-]{1,2}\s?|\s/\s|\s)(?:'.self::CLOCK.'|'.self::DAY.'))*$~Du';

    /** Des dates et des heures qu'un petit nombre précède ou suit (« 30/12/2026 2 personnes »), ou des milliers (« 10 000 - 15 000 »). */
    private const string PLAIN_FIGURES = '~^(?:(?:[1-9]\d?\s)?(?:'.self::CLOCK.'|'.self::DAY.')(?:(?:\s?[()-]{1,2}\s?|\s/\s|\s)(?:'.self::CLOCK.'|'.self::DAY.'))*(?:\)?\s[1-9]\d?)?'
        .'|[1-9]\d{0,2}[\s.]\d{3}(?:\s?[/-]\s?[1-9]\d{0,2}[\s.]\d{3})*)$~Du';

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

        return !self::designates($text, $private);
    }

    /**
     * Si tous les mots d'un de ces noms sont dans le texte.
     *
     * @param list<string> $names
     */
    private static function designates(string $text, array $names): bool
    {
        // Un signe invisible peut couper un mot comme en coller deux : les deux lectures comptent.
        $words = [...self::words($text), ...self::words((string) preg_replace('/\p{Cf}+/u', ' ', $text))];

        foreach ($names as $name) {
            $name = self::words($name);

            if ([] !== $name && [] === array_diff($name, $words)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Si le texte peut partir vers un moteur de recherche quand les réglages y laissent les mots
     * privés ({@see Protection::PrivateSearch}) : un nom, un lieu, une rue ou une date passent ; un
     * secret, un courriel, un lien ou un numéro de téléphone, jamais.
     *
     * Un numéro de téléphone se reconnaît dans ses écritures courantes ({@see self::readsAsPhone()}). Le nom d'un site sans « https » ni « www » n'est pas un lien.
     */
    public static function allowsPrivateWords(string $text): bool
    {
        $text = trim($text);

        if ('' === $text || SecretMask::contains($text)) {
            return false;
        }

        foreach ([$text, self::composed($text)] as $read) {
            $read = preg_replace('/\s+/u', ' ', $read);

            if (null === $read || self::finds(self::CONTACT, $read) || self::finds(self::PHONE, $read) || self::readsAsPhone($read)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Si l'adresse d'une page peut s'ouvrir : elle ne porte ni secret, ni courriel, ni nom qui désigne la
     * personne. Une adresse nomme une page publique : un numéro, une date ou une rue y passent.
     *
     * @param list<string> $private les noms qui désignent la personne ; vide quand les réglages laissent les mots privés dans une recherche
     */
    public static function allowsAddress(string $address, array $private = []): bool
    {
        $read = rawurldecode($address);

        if (SecretMask::contains($address) || SecretMask::contains($read) || self::finds('/[\p{L}\p{N}._%+-]+@[\p{L}\p{N}-]+\.\p{L}/u', $read)) {
            return false;
        }

        return !self::designates($read, $private);
    }

    /**
     * Si une suite de chiffres peut être un numéro de téléphone : huit chiffres ou plus collés ou
     * reliés par un seul signe, neuf ou plus reliés par jusqu'à trois, huit quand le premier est un
     * zéro. Des dates, des heures et des milliers n'en sont pas un.
     */
    private static function readsAsPhone(string $text): bool
    {
        $text = preg_replace(['/\p{Pd}/u', '~[⁄∕]~u'], ['-', '/'], $text);
        $text = null === $text ? null : preg_replace_callback(self::HOUR, static fn (array $hour): string => $hour[1].':'.($hour[2] ?? '00'), $text);

        if (null === $text || false === preg_match_all(self::LOOSE_RUN, $text, $runs)) {
            return true;
        }

        foreach ($runs[0] as $run) {
            if (1 === preg_match(self::MOMENTS, $run)) {
                continue;
            }

            if (1 === preg_match('/^(?:0|(?:00)?33)[1-9]\d{8}$/D', self::digits($run))) {
                return true;
            }

            if (1 === preg_match(self::PLAIN_FIGURES, $run)) {
                continue;
            }

            $timeless = preg_replace('~'.self::CLOCK.'~u', '', $run) ?? $run;
            $digits = self::digits($timeless);

            if (self::finds(self::LONG_NUMBER, $run) || \strlen($digits) >= (str_starts_with($digits, '0') ? 8 : 9)) {
                return true;
            }
        }

        return false;
    }

    private static function digits(string $run): string
    {
        return preg_replace('/\D+/', '', $run) ?? $run;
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
            || self::finds(self::LONG_NUMBER, self::withoutDates($text));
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
