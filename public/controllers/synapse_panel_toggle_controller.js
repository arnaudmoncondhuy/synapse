import { Controller } from '@hotwired/stimulus';

/*
 * Le bouton qui ouvre et ferme le panneau de discussion, où qu'il soit posé dans la page : dans la
 * barre du haut, dans un menu, ou flottant contre le bord.
 *
 * Il ne connaît le panneau que par son identifiant : il le lui demande par un événement, et suit
 * ce que le panneau répond pour dire s'il est ouvert.
 */
export default class extends Controller {
    static values = { panel: String };

    connect() {
        this.follow = (event) => {
            if (event.detail.panel === this.panelValue) {
                this.element.setAttribute('aria-expanded', String(event.detail.open));
            }
        };
        window.addEventListener('synapse:panel', this.follow);
    }

    disconnect() {
        window.removeEventListener('synapse:panel', this.follow);
    }

    toggle() {
        window.dispatchEvent(new CustomEvent('synapse:toggle-panel', { detail: { panel: this.panelValue } }));
    }
}
