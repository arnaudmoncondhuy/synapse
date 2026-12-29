import { Controller } from '@hotwired/stimulus';

/*
 * L'écriture d'une consigne. Ses variables et les mots à garder ressortent dans le texte, et un clic
 * sur l'un d'eux, dans la liste, l'ajoute à l'endroit du curseur.
 *
 * Une zone de saisie ne sait pas teinter un mot : la cible `marks`, posée derrière `text`, répète son
 * texte sans l'écrire et n'en peint que les fonds. Les deux ont la même mise en forme, et défilent
 * ensemble.
 *
 * Chaque cible `word` porte dans `data-word` ce qu'un clic ajoute, dans `data-name` le nom de la
 * variable quand c'en est une, et `data-expected` quand le texte ne devrait pas la perdre : elle
 * reçoit alors `data-missing` tant qu'il ne l'a pas.
 *
 * Sans script, les mots restent une liste à lire, et la zone de saisie une zone ordinaire.
 */
export default class extends Controller {
    static targets = ['text', 'marks', 'word'];

    connect() {
        // Le plus long d'abord : un mot qui en commence un autre ne le coupe pas.
        const patterns = this.wordTargets.map(patternOf).sort((one, other) => other.length - one.length);
        this.words = patterns.length ? new RegExp(patterns.join('|'), 'g') : null;
        this.placed = false;

        for (const word of this.wordTargets) {
            word.disabled = false;
        }

        this.paint();
    }

    /** Le curseur a été posé dans le texte : c'est là que se fera l'ajout, et non plus à la fin. */
    place() {
        this.placed = true;
    }

    paint() {
        const text = this.textTarget.value;
        const pieces = [];
        let cursor = 0;

        for (const found of this.words ? text.matchAll(this.words) : []) {
            const mark = document.createElement('mark');
            mark.dataset.kind = found[0].startsWith('{{') ? 'variable' : 'kept';
            mark.textContent = found[0];
            pieces.push(text.slice(cursor, found.index), mark);
            cursor = found.index + found[0].length;
        }

        // Le dernier retour à la ligne d'un bloc ne compte pas dans sa hauteur, celui d'une zone de saisie si.
        this.marksTarget.replaceChildren(...pieces, `${text.slice(cursor)}\n`);
        this.follow();

        for (const word of this.wordTargets) {
            word.toggleAttribute('data-missing', 'expected' in word.dataset && !new RegExp(patternOf(word)).test(text));
        }
    }

    follow() {
        this.marksTarget.scrollTop = this.textTarget.scrollTop;
    }

    insert({ currentTarget }) {
        const text = this.textTarget;
        const { word } = currentTarget.dataset;

        if (!this.placed) {
            text.setSelectionRange(text.value.length, text.value.length);
        }

        text.focus();

        // Cette commande garde l'annulation du navigateur ; il peut la refuser, pas l'écriture directe.
        if (!document.execCommand('insertText', false, word)) {
            text.setRangeText(word, text.selectionStart, text.selectionEnd, 'end');
            text.dispatchEvent(new Event('input', { bubbles: true }));
        }
    }
}

/** Ce qui se cherche dans le texte : une variable s'y écrit avec ou sans blancs entre ses accolades. */
function patternOf({ dataset: { word, name } }) {
    return name ? `\\{\\{\\s*${name}\\s*\\}\\}` : word.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
}
