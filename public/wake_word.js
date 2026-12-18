/*
 * Le mot qui réveille l'assistant, tel que la reconnaissance de la parole peut le rendre.
 *
 * La reconnaissance n'entend pas un nom propre : elle entend des sons et cherche des mots
 * français, et un même nom lui revient sous plusieurs graphies. La reconnaissance est donc large —
 * une lettre de travers passe, deux au-delà de six lettres —, et plusieurs graphies peuvent
 * s'écrire, séparées par une virgule : chacune réveille à elle seule.
 *
 * Tout se fait mot à mot, jamais par position dans le texte simplifié : retirer les accents
 * raccourcit la chaîne, et une coupe calculée sur elle tomberait au milieu d'un mot.
 */

/** Ce qui compte comme un mot, accents et chiffres compris. */
const WORD = /[\p{L}\p{N}]+/gu;

/** Sans accents ni majuscules. */
const plain = (word) => word.toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '');

const spellings = (setting) => (setting ?? '')
    .split(/[\s,;]+/)
    .map((word) => plain(word.trim()))
    .filter((word) => word !== '');

/** Les lettres qu'on laisse passer : aucune sur un mot court, qui ouvrirait sur trop de mots. */
const tolerance = (word) => {
    if (word.length <= 4) {
        return 0;
    }

    return word.length <= 6 ? 1 : 2;
};

/** De combien de lettres ces deux mots diffèrent, compté jusqu'à la limite seulement. */
const differ = (heard, wanted, limit) => {
    if (Math.abs(heard.length - wanted.length) > limit) {
        return limit + 1;
    }

    let previous = Array.from({ length: wanted.length + 1 }, (_, index) => index);

    for (let i = 1; i <= heard.length; i += 1) {
        const current = [i];
        let best = i;

        for (let j = 1; j <= wanted.length; j += 1) {
            const cost = heard[i - 1] === wanted[j - 1] ? 0 : 1;

            current[j] = Math.min(current[j - 1] + 1, previous[j] + 1, previous[j - 1] + cost);
            best = Math.min(best, current[j]);
        }

        if (best > limit) {
            return limit + 1;
        }

        previous = current;
    }

    return previous[wanted.length];
};

const matches = (heard, wanted) => wanted.some((word) => differ(heard, word, tolerance(word)) <= tolerance(word));

/** Où le mot de réveil s'achève dans la phrase entendue, ou -1 s'il n'y est pas. */
export function wakesAt(phrase, setting) {
    const wanted = spellings(setting);

    if (wanted.length === 0) {
        return -1;
    }

    WORD.lastIndex = 0;

    let found = null;

    while ((found = WORD.exec(phrase)) !== null) {
        if (matches(plain(found[0]), wanted)) {
            return found.index + found[0].length;
        }
    }

    return -1;
}

/** Ce qui suit le mot de réveil, ou rien quand la phrase ne le porte pas. */
export function afterTheWord(phrase, setting) {
    const end = wakesAt(phrase, setting);

    return end === -1 ? null : phrase.slice(end).replace(/^[\s,.!?;:]+/, '').trim();
}
