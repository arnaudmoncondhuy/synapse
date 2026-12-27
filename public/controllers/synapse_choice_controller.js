import { Controller } from '@hotwired/stimulus';

/*
 * Une ligne de l'onglet « Modèles » : son résumé suit ce qui se choisit dedans, avant même
 * l'enregistrement.
 *
 * `planned` : les secours de son niveau, qui servent quand la ligne n'a pas de modèle à elle ;
 * `more` : ses secours au-delà des deux qui se choisissent.
 */
export default class extends Controller {
    static targets = ['model', 'thinking', 'fallbacks', 'modelChoice', 'thinkingChoice', 'fallbackChoice'];

    static values = { planned: String, more: String };

    refresh() {
        const shown = (select) => select.selectedOptions[0]?.dataset.shown ?? select.selectedOptions[0]?.textContent.trim() ?? '';

        this.modelTarget.textContent = shown(this.modelChoiceTarget);

        if (this.hasThinkingTarget) {
            this.thinkingTarget.textContent = shown(this.thinkingChoiceTarget);
        }

        const chosen = this.fallbackChoiceTargets.filter((select) => select.value).map(shown);
        const own = [...new Set(chosen), ...(chosen.length && this.moreValue ? [this.moreValue] : [])].join(', puis ');
        const fallbacks = this.modelChoiceTarget.value ? own : this.plannedValue;

        this.fallbacksTarget.textContent = fallbacks ? `Secours : ${fallbacks}` : 'Aucun secours';
    }
}
