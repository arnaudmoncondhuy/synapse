import { Controller } from '@hotwired/stimulus';

/*
 * Une page qui se lit dans une fenêtre plein écran, posée sur un <dialog> que le serveur rend déjà
 * ouvert. Ce comportement la rouvre avec `showModal()` : le clavier et le lecteur d'écran ne vont
 * plus dans ce qu'elle recouvre.
 *
 * La fermer, c'est quitter la page : Échap suit le lien de la cible `close`, comme un clic, et ce qui
 * n'est pas enregistré retient l'un comme l'autre. Un navigateur ne laisse retenir qu'un Échap sur
 * deux : au second, il ferme la fenêtre sans demander, et elle se rouvre avant de suivre le lien.
 *
 * Sans script, la fenêtre reste ouverte et son lien la ferme.
 */
export default class extends Controller {
    static targets = ['close'];

    connect() {
        this.leave = (event) => {
            // Un `cancel` qui ne se retient pas annonce un `close`, qui posera la question à sa place.
            if (event.target !== this.element || (event.type === 'cancel' && !event.cancelable)) {
                return;
            }

            event.preventDefault();
            this.show();
            this.closeTarget.click();
        };

        this.element.addEventListener('cancel', this.leave);
        this.element.addEventListener('close', this.leave);
        this.element.removeAttribute('open');
        this.show();
    }

    disconnect() {
        this.element.removeEventListener('cancel', this.leave);
        this.element.removeEventListener('close', this.leave);
    }

    show() {
        if (!this.element.open) {
            this.element.showModal();
            this.element.focus();
        }
    }
}
