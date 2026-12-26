<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Repère les secrets d'un texte et les remplace par « ••• », pour que rien de ce qui part vers une
 * IA hors du serveur ne les porte. Sont repérés :
 *
 * - un secret annoncé : un mot comme « mot de passe », « mdp », « code », « PIN », « digicode »,
 *   « clé wifi », suivi de sa valeur, après « : », « = » ou « c'est », ou à quelques mots de là
 *   quand elle a un chiffre ou un signe ;
 * - un numéro de carte bancaire ou un IBAN, reconnus à leur chiffre de contrôle ;
 * - un mot qui a la forme d'un mot de passe (minuscules, majuscules, chiffres et signes mêlés) ou
 *   d'une clé tirée au hasard (une longue suite de lettres et de chiffres) ;
 * - ce qui a la forme d'un accès : le paramètre d'une adresse qui porte un jeton ou une clé, un
 *   jeton signé, une clé d'hébergeur, ce qui suit « Bearer ».
 *
 * Le repérage se fait sans IA, sur le serveur. Il ne voit pas un mot de passe banal écrit sans rien
 * qui l'annonce.
 */
final class SecretMask
{
    public const string MASK = '•••';

    /** Les formes d'un accès ; la première parenthèse en est la valeur. */
    private const array ACCESSES = [
        '/[?&#;](?:[\w-]*[_-])?(?:token|key|apikey|code|secret|sig|signature)=([^\s&#"\'<>]{16,})/i',
        '/\bBearer\s+(?=\S*\d|\S{20})([\w.~+\/=-]{16,})/i',
        '/\b(eyJ[\w-]{5,}\.[\w-]{5,}\.[\w-]{5,})/',
        '/\b((?:AKIA|ASIA)[A-Z0-9]{16})\b/',
    ];

    /** Une adresse de courriel. */
    private const string EMAIL = '/[\p{L}\p{N}._%+-]+@[\p{L}\p{N}-]+(?:\.[\p{L}\p{N}-]+)*\.\p{L}{2,}/u';

    /**
     * Un numéro de téléphone : « 06 12 34 56 78 », « 06.12.34.56.78 », « +33 6 12 34 56 78 »,
     * « (0)6 12… ». Il faut au moins neuf chiffres pour qu'une suite soit prise pour un numéro.
     */
    private const string PHONE = '/(?<![\p{L}\p{N}])(?:\+\d{1,3}[\s.-]?)?(?:\(0\)[\s.-]?)?\d{1,4}(?:[\s.-]?\d{2,4}){3,5}(?![\p{L}\p{N}])/u';

    /** Combien de mots après l'annonce la valeur peut se trouver (« code du portail de la maison : 4512 »). */
    private const int REACH = 6;

    /** Les mots qui annoncent un secret à eux seuls, sans accent ni majuscule. */
    private const array KEYWORDS = ['mdp', 'motdepasse', 'mot-de-passe', 'password', 'passwd', 'pwd', 'pass', 'passphrase', 'code', 'codes', 'digicode', 'pin', 'puk', 'cryptogramme', 'cvv', 'cvc', 'wpa', 'wpa2', 'otp', 'token'];

    /** Les annonces en plusieurs mots. */
    private const array PHRASES = [['mot', 'de', 'passe'], ['mots', 'de', 'passe'], ['cle', 'wifi'], ['cle', 'wi-fi'], ['cle', 'wpa'], ['cle', 'wpa2'], ['cle', 'api'], ['cle', 'de', 'securite']];

    /** Un « code » qui n'est pas un secret, d'après les mots qui le suivent. */
    private const array PUBLIC_CODES = ['postal', 'postale', 'postaux', 'route', 'source', 'barre', 'barres', 'promo', 'erreur', 'couleur', 'civil', 'vestimentaire', 'naf', 'ape'];

    /** Ce qui sépare l'annonce de sa valeur. */
    private const array SEPARATORS = [':', '=', '->', '=>', '→', '-', '–', '—', 'est', "c'est", 'cest', 'is'];

    /**
     * Les petits mots d'une phrase, qui ne sont jamais la valeur : « le code est dans le tiroir »
     * dit où il est, pas ce qu'il est. La recherche s'arrête sur eux.
     */
    private const array STOPWORDS = ['dans', 'sur', 'sous', 'chez', 'avec', 'pour', 'par', 'en', 'au', 'aux', 'le', 'la', 'les', 'un', 'une', 'des', 'du', 'de', 'pas', 'plus', 'toujours', 'encore', 'ici', 'la-bas', 'ecrit', 'note', 'marque', 'colle', 'affiche', 'derriere', 'dessous', 'dessus', 'perdu', 'oublie', 'change', 'nouveau', 'ancien', 'faux', 'bon', 'trop', 'tres', 'celui', 'celle', 'ce', 'cet', 'cette', 'mon', 'ma', 'mes', 'ton', 'ta', 'tes', 'son', 'sa', 'ses', 'notre', 'votre', 'leur', 'que', 'qui', 'quoi', 'comme', 'et', 'ou'];

    /** Un numéro qui passe le contrôle d'une carte mais en est un autre, d'après le mot qui le précède. */
    private const array NOT_CARDS = ['siret', 'siren', 'tva', 'commande', 'facture', 'colis', 'suivi'];

    /**
     * Le texte sans ses adresses de courriel ni ses numéros de téléphone : ce qu'un texte venu du
     * dehors porte des coordonnées d'autres personnes.
     */
    public static function hideContacts(string $text): string
    {
        $text = (string) preg_replace(self::EMAIL, self::MASK, $text);

        return (string) preg_replace_callback(self::PHONE, static function (array $match) use ($text): string {
            [$number, $at] = $match[0];
            $before = mb_strtolower(mb_scrub(substr($text, max(0, $at - 24), min($at, 24))));

            foreach (self::NOT_CARDS as $word) {
                if (str_contains($before, $word)) {
                    return $number;
                }
            }

            return \strlen((string) preg_replace('/\D/', '', $number)) >= 9 ? self::MASK : $number;
        }, $text, flags: \PREG_OFFSET_CAPTURE);
    }

    public static function hide(string $text): string
    {
        // Du dernier au premier, pour que chaque remplacement laisse les autres à leur place.
        foreach (array_reverse(self::ranges($text)) as [$start, $length]) {
            $text = substr_replace($text, self::MASK, $start, $length);
        }

        return $text;
    }

    /**
     * Le message d'une panne, sans les paramètres des adresses qu'il cite ni ses secrets : une clé
     * se passe souvent dans l'adresse.
     */
    public static function hideInFailure(string $message): string
    {
        return self::hide((string) preg_replace('#(\bhttps?://[^\s?"\'<>]*)\?[^\s"\'<>]*#i', '$1', $message));
    }

    /**
     * Masque un texte rédigé d'après d'autres (un titre qu'une IA écrit en lisant un message) : ses
     * propres secrets, et chaque secret repéré dans les originaux, qu'elle a pu recopier
     * sans le mot qui l'annonçait.
     */
    public static function hideFrom(string $text, ?string ...$originals): string
    {
        $secrets = [];
        foreach ($originals as $original) {
            foreach (self::ranges($original ?? '') as [$start, $length]) {
                $secrets[] = substr((string) $original, $start, $length);
            }
        }
        // Le plus long d'abord : un secret qui en contient un autre part en entier.
        usort($secrets, static fn (string $a, string $b): int => \strlen($b) <=> \strlen($a));

        return str_replace($secrets, self::MASK, self::hide($text));
    }

    /**
     * Le début du texte, en caractères au plus, coupé avant un secret plutôt qu'au milieu : un
     * secret à moitié n'est plus reconnu, et son début partirait en clair.
     */
    public static function cut(string $text, int $length): string
    {
        $end = \strlen(mb_substr($text, 0, $length));
        foreach (self::ranges($text) as [$start, $size]) {
            if ($start < $end && $end < $start + $size) {
                $end = $start;
            }
        }

        return rtrim(substr($text, 0, $end));
    }

    /**
     * Le texte nomme un secret (« ton mot de passe », « le code du portail », « la clé wifi »), même
     * sans en donner la valeur ; un code public (postal, de la route…) n'en est pas un.
     */
    public static function names(string $text): bool
    {
        preg_match_all('/\S+/u', $text, $found);
        $words = array_map(self::normalized(...), $found[0]);
        foreach (array_keys($words) as $i) {
            if (0 === self::announcement($words, $i)) {
                continue;
            }
            if (!\in_array($words[$i], ['code', 'codes'], true) || [] === array_intersect(\array_slice($words, $i + 1, 3), self::PUBLIC_CODES)) {
                return true;
            }
        }

        return false;
    }

    public static function contains(string $text): bool
    {
        return [] !== self::ranges($text);
    }

    /**
     * Rend aux textes rédigés d'après la version masquée de l'original (ce qu'une IA écrit à partir
     * d'un message) les secrets de l'original : chaque « ••• » reprend, dans l'ordre, d'un
     * texte à l'autre, le secret caché à sa place. Rien quand leur nombre ne correspond pas : ils ne
     * se devinent pas.
     *
     * @param list<string> $written
     *
     * @return list<string>|null
     */
    public static function reveal(array $written, string $original): ?array
    {
        $secrets = array_map(static fn (array $range): string => substr($original, $range[0], $range[1]), self::ranges($original));
        $joined = implode("\x01", $written);
        if (substr_count($joined, "\x01") !== \count($written) - 1 || substr_count($joined, self::MASK) !== \count($secrets)) {
            return null;
        }
        $from = 0;
        foreach ($secrets as $secret) {
            $at = (int) strpos($joined, self::MASK, $from);
            $joined = substr_replace($joined, $secret, $at, \strlen(self::MASK));
            $from = $at + \strlen($secret);
        }

        return explode("\x01", $joined);
    }

    /**
     * Les secrets du texte, du premier au dernier, sans chevauchement.
     *
     * @return list<array{int, int}> début et longueur, en octets
     */
    private static function ranges(string $text): array
    {
        $ranges = [...self::cards($text), ...self::ibans($text), ...self::announced($text), ...self::shaped($text), ...self::accesses($text)];
        usort($ranges, static fn (array $a, array $b): int => $a[0] <=> $b[0] ?: $b[1] <=> $a[1]);
        $kept = [];
        $end = -1;
        foreach ($ranges as $range) {
            if ($range[0] < $end) {
                continue;
            }
            $kept[] = $range;
            $end = $range[0] + $range[1];
        }

        return $kept;
    }

    /**
     * @return list<array{int, int}> début et longueur, en octets
     */
    private static function cards(string $text): array
    {
        $ranges = [];
        preg_match_all('/(?<![\d])\d(?:[ \-]?\d){12,18}(?![\d])/', $text, $found, \PREG_OFFSET_CAPTURE);
        foreach ($found[0] as [$match, $offset]) {
            preg_match_all('/\S+/u', substr($text, max(0, $offset - 40), min(40, $offset)), $before);
            $announced = array_map(self::normalized(...), \array_slice($before[0], -3));
            if ([] !== array_intersect($announced, self::NOT_CARDS)) {
                continue;
            }
            if (self::luhn((string) preg_replace('/\D/', '', $match))) {
                $ranges[] = [$offset, \strlen($match)];
            }
        }

        return $ranges;
    }

    /**
     * @return list<array{int, int}>
     */
    private static function ibans(string $text): array
    {
        $ranges = [];
        preg_match_all('/\b[A-Z]{2}\d{2}(?: ?[A-Z0-9]{4}){2,7}(?: ?[A-Z0-9]{1,4})?\b/', $text, $found, \PREG_OFFSET_CAPTURE);
        foreach ($found[0] as [$match, $offset]) {
            $iban = str_replace(' ', '', $match);
            if (\strlen($iban) >= 15 && \strlen($iban) <= 34 && self::mod97($iban)) {
                $ranges[] = [$offset, \strlen($match)];
            }
        }

        return $ranges;
    }

    /**
     * La valeur qui suit une annonce : après un séparateur, le premier mot de trois signes au moins
     * (une adresse e-mail ou web, l'identifiant qui l'accompagne souvent, n'en est pas une) ; sans
     * séparateur, le premier mot qui a l'air d'un secret. Une fin de phrase arrête la recherche.
     *
     * @return list<array{int, int}>
     */
    private static function announced(string $text): array
    {
        preg_match_all('/\S+/u', $text, $found, \PREG_OFFSET_CAPTURE);
        $tokens = $found[0];
        $words = array_map(static fn (array $token): string => self::normalized($token[0]), $tokens);
        $ranges = [];
        $count = \count($tokens);
        for ($i = 0; $i < $count; ++$i) {
            $length = self::announcement($words, $i);
            if (0 === $length) {
                continue;
            }
            $last = $i + $length - 1;
            if (\in_array($words[$i], ['code', 'codes'], true) && [] !== array_intersect(\array_slice($words, $i + 1, 3), self::PUBLIC_CODES)) {
                continue;
            }
            // « mdp:Tr0ub4dor » : la valeur collée à l'annonce.
            if (null !== ($glued = self::glued($tokens[$last]))) {
                $ranges[] = $glued;
                $i = $last;
                continue;
            }
            $explicit = self::endsWithSeparator($tokens[$last][0]);
            if (self::endsSentence($tokens[$last][0])) {
                continue;
            }
            for ($j = $last + 1; $j < $count && $j <= $last + self::REACH; ++$j) {
                [$token, $offset] = $tokens[$j];
                if (\in_array($words[$j], self::SEPARATORS, true)) {
                    $explicit = true;
                    continue;
                }
                if (null !== ($glued = self::glued($tokens[$j]))) {
                    $ranges[] = $glued;
                    $i = $j;
                    break;
                }
                $core = self::core($token, $offset);
                $value = substr($text, $core[0], $core[1]);
                if (self::MASK === $value) {
                    break;
                }
                // Avant le séparateur, un petit mot fait partie de l'annonce (« le code du portail
                // est … ») ; après, il commence une phrase qui n'est pas la valeur.
                if (\in_array($words[$j], self::STOPWORDS, true)) {
                    if ($explicit) {
                        break;
                    }
                    continue;
                }
                if (mb_strlen($value) >= 3 && !self::isAddress($value) && ($explicit || self::looksSecret($value))) {
                    $ranges[] = $core;
                    $i = $j;
                    break;
                }
                if (self::endsWithSeparator($token)) {
                    $explicit = true;
                }
                if (self::endsSentence($token)) {
                    break;
                }
            }
        }

        return $ranges;
    }

    /**
     * Un mot qui a, seul, la forme d'un mot de passe ou d'une clé.
     *
     * @return list<array{int, int}>
     */
    private static function shaped(string $text): array
    {
        $ranges = [];
        preg_match_all('/\S+/u', $text, $found, \PREG_OFFSET_CAPTURE);
        foreach ($found[0] as [$token, $offset]) {
            $core = self::core($token, $offset);
            $value = substr($text, $core[0], $core[1]);
            if (self::isAddress($value)) {
                continue;
            }
            $classes = (int) preg_match('/\p{Ll}/u', $value) + (int) preg_match('/\p{Lu}/u', $value) + (int) preg_match('/\d/', $value) + (int) preg_match('/[!#$%&*+=?@^_~|<>{}\[\]\/\\\\;]/', $value);
            $password = mb_strlen($value) >= 8 && 4 === $classes;
            $key = mb_strlen($value) >= 24 && 1 === preg_match('/^[A-Za-z0-9_\-]+$/', $value) && 1 === preg_match('/\d/', $value) && 1 === preg_match('/[A-Za-z]/', $value);
            if ($password || $key) {
                $ranges[] = $core;
            }
        }

        return $ranges;
    }

    /**
     * Ce qui ouvre un accès à qui le tient.
     *
     * @return list<array{int, int}>
     */
    private static function accesses(string $text): array
    {
        $ranges = [];

        foreach (self::ACCESSES as $form) {
            preg_match_all($form, $text, $found, \PREG_OFFSET_CAPTURE);

            foreach ($found[1] as [$value, $offset]) {
                $ranges[] = [$offset, \strlen($value)];
            }
        }

        return $ranges;
    }

    /**
     * Combien de mots fait l'annonce qui commence ici, zéro s'il n'y en a pas.
     *
     * @param list<string> $words
     */
    private static function announcement(array $words, int $at): int
    {
        foreach (self::PHRASES as $phrase) {
            $slice = \array_slice($words, $at, \count($phrase));
            // « mot de passe: Soleil2024 » : le dernier mot de l'annonce porte le séparateur collé.
            if (\count($slice) === \count($phrase)) {
                $slice[\count($slice) - 1] = preg_split('/[:=]/', $slice[\count($slice) - 1], 2)[0] ?? '';
            }
            if ($slice === $phrase) {
                return \count($phrase);
            }
        }
        $word = $words[$at];
        $head = preg_split('/[:=]/', $word, 2)[0] ?? $word;

        return \in_array($word, self::KEYWORDS, true) || ('' !== $head && $head !== $word && \in_array($head, self::KEYWORDS, true)) ? 1 : 0;
    }

    /**
     * La valeur collée derrière « : » ou « = » dans un même mot (« mdp:Tr0ub4dor », « wifi=abc123 »).
     *
     * @param array{string, int} $token
     *
     * @return array{int, int}|null
     */
    private static function glued(array $token): ?array
    {
        [$word, $offset] = $token;
        if (1 !== preg_match('/^[^:=]+[:=]+(?!\/\/)(.+)$/u', $word, $parts, \PREG_OFFSET_CAPTURE) || self::isAddress($word)) {
            return null;
        }
        [$start, $length] = self::core($parts[1][0], $offset + $parts[1][1]);

        return $length > 0 ? [$start, $length] : null;
    }

    /**
     * Le mot sans la ponctuation qui l'entoure.
     *
     * @return array{int, int}
     */
    private static function core(string $token, int $offset): array
    {
        $trimmed = (string) preg_replace('/^[("«\'“]+/u', '', $token);
        $start = $offset + \strlen($token) - \strlen($trimmed);
        $trimmed = (string) preg_replace('/[.,;:!?)»"\'”]+$/u', '', $trimmed);

        return [$start, \strlen($trimmed)];
    }

    private static function looksSecret(string $value): bool
    {
        // Une heure, une date, un rang ou un petit nombre ne sont pas des secrets.
        if (1 === preg_match('/^(\d{1,2}h\d{0,2}|\d{1,2}:\d{2}|\d{1,2}\/\d{1,2}(\/\d{2,4})?|\d{1,3}(er|e|eme|ème)?)$/iu', $value)) {
            return false;
        }

        return 1 === preg_match('/\d/', $value) || 1 === preg_match('/[!#$%&*+=?@^_~|<>{}\[\]\/\\\\]/', $value);
    }

    private static function isAddress(string $value): bool
    {
        return 1 === preg_match('/^[^@\s]+@[^@\s]+\.[a-z]{2,}$/i', $value)
            || 1 === preg_match('#^(https?://|www\.)#i', $value)
            // « exemple.fr/Dossier/Page2 » : un nom de domaine s'écrit en minuscules, son chemin non.
            || 1 === preg_match('#^[a-z0-9-]+(\.[a-z0-9-]+)*\.[a-z]{2,}(/\S*)?$#', $value);
    }

    private static function endsWithSeparator(string $token): bool
    {
        return 1 === preg_match('/[:=]$/', $token);
    }

    private static function endsSentence(string $token): bool
    {
        return 1 === preg_match('/[.!?;]$/u', $token);
    }

    private static function normalized(string $word): string
    {
        $word = mb_strtolower((string) preg_replace('/^[.,;!?()"«»“”]+|[.,;!?()"«»“”]+$/u', '', $word));

        return strtr($word, ['é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'à' => 'a', 'â' => 'a', 'î' => 'i', 'ï' => 'i', 'ô' => 'o', 'û' => 'u', 'ù' => 'u', 'ç' => 'c', '’' => "'"]);
    }

    private static function luhn(string $digits): bool
    {
        $sum = 0;
        $double = false;
        for ($i = \strlen($digits) - 1; $i >= 0; --$i) {
            $digit = (int) $digits[$i];
            if ($double) {
                $digit *= 2;
                if ($digit > 9) {
                    $digit -= 9;
                }
            }
            $sum += $digit;
            $double = !$double;
        }

        return 0 === $sum % 10;
    }

    private static function mod97(string $iban): bool
    {
        $moved = substr($iban, 4).substr($iban, 0, 4);
        $numeric = '';
        foreach (str_split($moved) as $char) {
            $numeric .= ctype_alpha($char) ? (string) (\ord($char) - 55) : $char;
        }
        $rest = 0;
        foreach (str_split($numeric, 7) as $chunk) {
            $rest = (int) ($rest.$chunk) % 97;
        }

        return 1 === $rest;
    }
}
