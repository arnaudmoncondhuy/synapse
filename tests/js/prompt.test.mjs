import { test } from 'node:test';
import assert from 'node:assert/strict';
import { registerHooks } from 'node:module';

const BASE = 'data:text/javascript,export class Controller {}';
registerHooks({
    resolve: (name, context, next) => (name === '@hotwired/stimulus' ? { url: BASE, shortCircuit: true } : next(name, context)),
});
const { default: SynapsePrompt } = await import('../../public/controllers/synapse_prompt_controller.js');

globalThis.document = {
    createElement: (tag) => ({ tag, dataset: {}, textContent: '' }),
    // Un navigateur qui ne connaît pas la commande : l'ajout passe par l'écriture directe.
    execCommand: () => false,
};

/** Un mot de la liste, tel que le serveur le rend : éteint, et nommé quand c'est une variable. */
const word = (written, { name = null, expected = true } = {}) => {
    const attributes = new Set();

    return {
        disabled: true,
        dataset: { word: written, ...(name ? { name } : {}), ...(expected ? { expected: '' } : {}) },
        toggleAttribute: (attribute, on) => { attributes[on ? 'add' : 'delete'](attribute); },
        missing: () => attributes.has('data-missing'),
    };
};

/** La zone de saisie d'une consigne, avec ce que le script en lit et ce qu'il y écrit. */
const written = (value, ...words) => {
    const page = new SynapsePrompt();
    const text = new EventTarget();
    Object.assign(text, {
        value,
        scrollTop: 0,
        selectionStart: 0,
        selectionEnd: 0,
        focused: 0,
        focus: () => { text.focused += 1; page.place(); },
        setSelectionRange: (start, end) => { text.selectionStart = start; text.selectionEnd = end; },
        setRangeText: (added, start, end) => {
            text.value = text.value.slice(0, start) + added + text.value.slice(end);
            text.selectionStart = text.selectionEnd = start + added.length;
        },
    });
    text.addEventListener('input', () => page.paint());
    page.textTarget = text;
    page.marksTarget = { scrollTop: 0, pieces: [], replaceChildren(...pieces) { this.pieces = pieces; } };
    page.wordTargets = words;
    page.connect();

    return page;
};

const marked = (page) => page.marksTarget.pieces.filter((piece) => typeof piece !== 'string').map((mark) => [mark.dataset.kind, mark.textContent]);
const repeated = (page) => page.marksTarget.pieces.map((piece) => (typeof piece === 'string' ? piece : piece.textContent)).join('');

test('les variables et les mots à garder ressortent dans le texte, chacun à sa façon', () => {
    const page = written('Aide {{ prenom }}, dit {{prenom}}, avec garder_note.', word('{{ prenom }}', { name: 'prenom' }), word('garder_note'));

    assert.deepEqual(marked(page), [['variable', '{{ prenom }}'], ['variable', '{{prenom}}'], ['kept', 'garder_note']]);
});

test('une variable collée avec des espaces insécables compte comme les autres, ainsi que le serveur la lit', () => {
    const variable = word('{{ prenom }}', { name: 'prenom' });
    const page = written('Aide {{\u00a0prenom\u00a0}}.', variable);

    assert.deepEqual(marked(page), [['variable', '{{\u00a0prenom\u00a0}}']]);
    assert.equal(variable.missing(), false);
});

test('ce qui est posé derrière la zone de saisie répète son texte, au signe près', () => {
    const text = 'Aide {{ prenom }} <b>vite</b>.\n\nPuis garder_note.\n';

    assert.equal(repeated(written(text, word('{{ prenom }}', { name: 'prenom' }), word('garder_note'))), `${text}\n`);
    assert.equal(repeated(written(text)), `${text}\n`, 'sans rien à marquer non plus');
});

test('une variable inconnue ne ressort pas : l\'enregistrement la refusera', () => {
    assert.deepEqual(marked(written('Aide {{ prenon }}.', word('{{ prenom }}', { name: 'prenom' }))), []);
});

test('un mot à garder se cherche tel quel, et ne se fait pas couper par un plus court', () => {
    const page = written('Appelle note.save ou note.save_all, pas noteXsave.', word('note.save'), word('note.save_all'));

    assert.deepEqual(marked(page), [['kept', 'note.save'], ['kept', 'note.save_all']]);
});

test('un mot que le texte a perdu se dit absent, et cesse de l\'être dès qu\'il y revient', () => {
    const kept = word('garder_note');
    const variable = word('{{ prenom }}', { name: 'prenom' });
    const offered = word('{{ faits }}', { name: 'faits', expected: false });
    const page = written('Aide {{prenom}} avec garder_note.', kept, variable, offered);
    assert.deepEqual([kept, variable, offered].map((each) => each.missing()), [false, false, false], 'une variable que le code n\'emploie pas n\'est pas une perte');

    page.textTarget.value = 'Aide la personne.';
    page.paint();
    assert.deepEqual([kept, variable, offered].map((each) => each.missing()), [true, true, false]);

    page.insert({ currentTarget: kept });
    assert.equal(kept.missing(), false);
});

test('un clic sur un mot l\'ajoute à l\'endroit du curseur, à la place de ce qui est sélectionné', () => {
    const kept = word('garder_note');
    const page = written('Appelle ici pour finir.', kept);
    page.place();
    page.textTarget.setSelectionRange(8, 11);

    page.insert({ currentTarget: kept });

    assert.equal(page.textTarget.value, 'Appelle garder_note pour finir.');
    assert.equal(page.textTarget.selectionStart, 19, 'le curseur suit le mot ajouté');
    assert.equal(page.textTarget.focused, 1, 'la frappe continue dans le texte');
});

test('quand le navigateur ajoute le mot lui-même, il ne s\'ajoute pas une seconde fois', () => {
    const kept = word('garder_note');
    const page = written('Appelle ', kept);
    const { execCommand } = document;
    document.execCommand = (command, _, added) => {
        assert.equal(command, 'insertText');
        page.textTarget.setRangeText(added, page.textTarget.selectionStart, page.textTarget.selectionEnd);
        page.textTarget.dispatchEvent(new Event('input'));

        return true;
    };

    page.insert({ currentTarget: kept });
    document.execCommand = execCommand;

    assert.equal(page.textTarget.value, 'Appelle garder_note');
    assert.equal(kept.missing(), false);
});

test('sans curseur posé dans le texte, le mot s\'ajoute à la fin', () => {
    const variable = word('{{ prenom }}', { name: 'prenom' });
    const page = written('Bonjour ', variable);

    page.insert({ currentTarget: variable });
    page.insert({ currentTarget: variable });

    assert.equal(page.textTarget.value, 'Bonjour {{ prenom }}{{ prenom }}');
});

test('la liste ne se clique qu\'avec le script, et les fonds défilent avec le texte', () => {
    const kept = word('garder_note');
    const page = written('garder_note', kept);
    assert.equal(kept.disabled, false);

    page.textTarget.scrollTop = 140;
    page.follow();
    assert.equal(page.marksTarget.scrollTop, 140);
});
