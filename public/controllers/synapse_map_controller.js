import { Controller } from '@hotwired/stimulus';

/*
 * Les tâches des pages de suivi, en liste et en carte. Sur la carte, un nœud survolé éclaire ses
 * traits et grise les autres ; un lien vers une fiche de la même page l'ouvre et la fait venir à
 * l'écran. Une page qui s'ouvre à l'adresse d'une fiche l'ouvre aussi : la carte renvoie ainsi à la
 * fiche d'une tâche, qui est dans la liste.
 *
 * Sans script, chaque nœud reste un lien vers sa fiche : la page y saute, fiche fermée.
 */
export default class extends Controller {
    static targets = ['drawing'];

    connect() {
        this.openAddressed();
    }

    openAddressed() {
        const id = decodeURIComponent(window.location.hash.slice(1));
        const card = id ? document.getElementById(id) : null;

        if (card instanceof HTMLDetailsElement && this.element.contains(card)) {
            card.open = true;
            card.scrollIntoView({ block: 'start' });
        }
    }

    pick(event) {
        const id = (event.currentTarget.getAttribute('href') || '').replace(/^#/, '');
        const card = id ? document.getElementById(id) : null;

        if (!card) {
            return;
        }

        event.preventDefault();
        card.open = true;
        card.scrollIntoView({ behavior: 'smooth', block: 'start' });
        history.replaceState(null, '', '#' + id);

        if (this.hasDrawingTarget) {
            this.drawingTarget.querySelectorAll('[data-selected]').forEach((node) => node.removeAttribute('data-selected'));
            this.drawingTarget.querySelector(`[data-node="${CSS.escape(id)}"]`)?.setAttribute('data-selected', '');
        }
    }

    light(event) {
        if (!this.hasDrawingTarget) {
            return;
        }

        const id = event.currentTarget.dataset.node;

        this.drawingTarget.setAttribute('data-focus', '');
        this.drawingTarget.querySelectorAll('path[data-from], path[data-to]').forEach((path) => {
            path.toggleAttribute('data-lit', path.dataset.from === id || path.dataset.to === id);
        });
    }

    dim() {
        if (!this.hasDrawingTarget) {
            return;
        }

        this.drawingTarget.removeAttribute('data-focus');
        this.drawingTarget.querySelectorAll('path[data-lit]').forEach((path) => path.removeAttribute('data-lit'));
    }
}
