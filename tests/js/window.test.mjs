import { test } from 'node:test';
import assert from 'node:assert/strict';
import { registerHooks } from 'node:module';

const BASE = 'data:text/javascript,export class Controller {}';
registerHooks({
    resolve: (name, context, next) => (name === '@hotwired/stimulus' ? { url: BASE, shortCircuit: true } : next(name, context)),
});
const { default: SynapseWindow } = await import('../../public/controllers/synapse_window_controller.js');

/** Une fenêtre que le serveur a rendue ouverte, et les fois où son lien « Fermer » est suivi. */
const opened = () => {
    const page = new SynapseWindow();
    const dialog = new EventTarget();
    dialog.open = true;
    dialog.shown = 0;
    dialog.removeAttribute = () => { dialog.open = false; };
    dialog.showModal = () => { dialog.open = true; dialog.shown += 1; };
    dialog.focus = () => {};
    page.element = dialog;
    page.left = 0;
    page.closeTarget = { click: () => { page.left += 1; } };
    page.connect();

    return page;
};

test('la fenêtre rendue par le serveur se rouvre au-dessus de la page', () => {
    const { element } = opened();

    assert.equal(element.open, true);
    assert.equal(element.shown, 1);
});

test('Échap suit le lien « Fermer » au lieu de fermer la fenêtre', () => {
    const page = opened();
    const escape = new Event('cancel', { cancelable: true });
    page.element.dispatchEvent(escape);

    assert.equal(escape.defaultPrevented, true);
    assert.equal(page.left, 1);
    assert.equal(page.element.open, true);
});

test('un Échap que le navigateur ne laisse pas retenir rouvre la fenêtre et ne demande qu\'une fois', () => {
    const page = opened();
    page.element.dispatchEvent(new Event('cancel', { cancelable: false }));
    page.element.open = false;
    page.element.dispatchEvent(new Event('close'));

    assert.equal(page.left, 1);
    assert.equal(page.element.open, true);
});

test('la page quittée, la fenêtre n\'écoute plus rien', () => {
    const page = opened();
    page.disconnect();
    page.element.dispatchEvent(new Event('cancel', { cancelable: true }));

    assert.equal(page.left, 0);
});
