import { Controller } from '@hotwired/stimulus';

/*
 * L'interrupteur d'un modèle du catalogue : il s'enregistre sans recharger la page.
 *
 * Le formulaire part en arrière-plan et le serveur répond l'état enregistré. L'interrupteur prend
 * cet état, son libellé, sa bulle et la marque `data-active` de sa ligne suivent, et la ligne « En vigueur » de la page (cible
 * `version`, posée hors du formulaire et retrouvée par `data-synapse-model-switch-version`) dit
 * la nouvelle version. Un refus remet l'interrupteur où il était et s'affiche en message. Si
 * l'envoi en arrière-plan échoue, le formulaire part comme sans script.
 */
export default class extends Controller {
    static targets = ['input', 'enable', 'label'];
    static values = { name: String };

    async toggle() {
        const input = this.inputTarget;
        const before = !input.checked;
        input.disabled = true;

        try {
            const response = await fetch(this.element.action, {
                method: 'POST',
                body: new FormData(this.element),
                headers: { Accept: 'application/json' },
            });
            const answer = await response.json();

            if (!response.ok) {
                this.show(before);
                this.flash(answer.message ?? 'Le changement n\'a pas été enregistré.', 'warning');

                return;
            }

            this.show(answer.active);
            const version = document.querySelector('[data-synapse-model-switch-version]');

            if (version && answer.version) {
                version.textContent = answer.version;
            }
        } catch {
            this.element.submit();
        } finally {
            input.disabled = false;
        }
    }

    show(active) {
        this.inputTarget.checked = active;
        this.element.closest('tr')?.toggleAttribute('data-active', active);
        this.enableTarget.value = active ? '0' : '1';
        this.inputTarget.setAttribute('aria-label', `${active ? 'Désactiver' : 'Activer'} ${this.nameValue}`);
        this.labelTarget.dataset.tooltip = active ? 'Activé : cliquer pour le désactiver' : 'Désactivé : cliquer pour l\'activer';
    }

    flash(message, tone) {
        window.dispatchEvent(new CustomEvent('flashes:show', { detail: { message, tone } }));
    }
}
