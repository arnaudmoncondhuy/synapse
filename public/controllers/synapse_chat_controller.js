import { Controller } from '@hotwired/stimulus';
import { Marked } from '../vendor/marked.js';
import { afterTheWord } from '../wake_word.js';

/*
 * La fenêtre de discussion : envoyer, lire la réponse en direct, décider d'un geste, changer de
 * conversation.
 *
 * Tout ce qui s'affiche vient de la page : les bulles, les cartes de geste et les noms de fichier
 * se tirent des modèles que les éléments posent, et les phrases d'erreur viennent du serveur. Ce
 * comportement ne fait que les remplir.
 *
 * La réponse arrive en événements envoyés par le serveur, lus au fil de l'eau : `step` dit ce que
 * l'assistant fait, `text` apporte un morceau du texte, `done` le texte final mis en forme par le
 * serveur et les gestes qui attendent, `error` la phrase à montrer. Pendant l'arrivée, le texte se
 * met en forme ici ; une fois fini, c'est la mise en forme du serveur qui reste, la même qu'au
 * rechargement.
 *
 * Pendant l'arrivée, l'envoi cède la place à l'arrêt : le serveur arrête la réponse à son prochain
 * pas et la clôt comme les autres. Une réponse qui se fait sans cette page — rouverte en cours de
 * route — se suit en relisant le fil jusqu'à ce qu'elle soit finie. Quand la réponse manque alors
 * que le message a été gardé, l'erreur propose de la refaire. À la fin de chaque réponse, la fenêtre
 * annonce `synapse:answered` (`conversation`, `ending`, `made`), pour la page qui voudrait se
 * remettre à jour après ce que l'assistant a fait.
 */

const FOLLOW_EVERY = 2000;
const TIME_AFTER = 3;

const SAFE_LINK = /^(https?:|mailto:|\/(?!\/)|#)/i;
const PLACEHOLDER = '00000000-0000-0000-0000-000000000000';

// La reconnaissance de la parole du navigateur, là où il en a une.
const Recognition = window.SpeechRecognition ?? window.webkitSpeechRecognition ?? null;

// La réponse sans la phrase écrite pour être dite ; tant que sa balise n'est pas refermée, ce qui
// la suit est encore cette phrase, et ne s'affiche pas.
const withoutVoice = (text) => text
    .replace(/<voix>[\s\S]*?<\/voix>\s*/, '')
    .replace(/<voix>[\s\S]*$/, '')
    .replace(/<\/?voix>/g, '');

const escape = (text) => String(text).replace(/[&<>"']/g, (character) => ({
    '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;',
}[character]));

/*
 * Rien de ce que dit la réponse ne s'exécute ni ne se charge : le HTML s'affiche en toutes
 * lettres, un lien qui lancerait du code perd son adresse, et une image se lit par son texte —
 * charger l'image d'une adresse dictée par la réponse enverrait une requête que personne n'a
 * voulue.
 */
const markdown = new Marked({
    gfm: true,
    breaks: false,
    renderer: {
        html(token) {
            return escape(token.text ?? token.raw ?? '');
        },
        link(token) {
            const text = this.parser.parseInline(token.tokens);

            return SAFE_LINK.test(token.href) ? `<a href="${escape(token.href)}" rel="noopener noreferrer">${text}</a>` : text;
        },
        image(token) {
            return escape(token.text ?? '');
        },
    },
});

export default class extends Controller {
    static targets = [
        'body', 'log', 'blank', 'step', 'stepLabel', 'stepTime', 'error', 'errorText', 'retry', 'stopButton',
        'mineTemplate', 'theirsTemplate', 'gestureTemplate', 'gesture',
        'form', 'input', 'files', 'chosen', 'chosenTemplate', 'chosenImageTemplate', 'fileTemplate', 'imageTemplate', 'sendButton', 'conversationField',
        'title', 'list', 'drawer', 'panel', 'paceLabel', 'micButton', 'spokenField', 'handsFreeButton',
    ];

    static values = {
        subject: String,
        conversation: String,
        threadUrl: String,
        listUrl: String,
        decideUrl: String,
        stopUrl: String,
        retryUrl: String,
        token: String,
        offline: String,
    };

    connect() {
        this.busy = false;
        this.pending = [];
        this.fillBack();

        if (this.hasPanelTarget) {
            this.asked = (event) => {
                if (event.detail.panel === this.panelTarget.id) {
                    this.toggle();
                }
            };
            window.addEventListener('synapse:toggle-panel', this.asked);
            this.show(sessionStorage.getItem(this.panelKey()) === 'open', false);
        }

        this.restoreDraft();
        this.scrollDown();
        this.followIfAnswering();

        if (this.hasMicButtonTarget && Recognition) {
            this.micButtonTarget.hidden = false;
        }

        if (this.hasHandsFreeButtonTarget && Recognition) {
            this.handsFreeButtonTarget.hidden = false;
        }
    }

    disconnect() {
        this.unfollow();
        this.stopClock();
        this.listening?.abort();
        this.silence();

        if (this.asked) {
            window.removeEventListener('synapse:toggle-panel', this.asked);
        }
    }

    keydown(event) {
        if (event.key === 'Enter' && !event.shiftKey && !event.isComposing) {
            event.preventDefault();
            this.formTarget.requestSubmit();
        }
    }

    typed() {
        this.grow();
        this.keepDraft();
        this.refresh();
    }

    grow() {
        const input = this.inputTarget;
        input.style.height = 'auto';
        input.style.height = `${input.scrollHeight}px`;
    }

    browse() {
        this.filesTarget.click();
    }

    choose() {
        const files = Array.from(this.filesTarget.files);

        // Vidé aussitôt : sans cela, choisir de nouveau le même fichier ne déclencherait rien.
        this.filesTarget.value = '';
        this.take(files);
    }

    /*
     * Une capture collée dans le champ se joint au message. Le presse-papier porte souvent
     * l'image et un texte à la fois : seule la présence d'un fichier décide, et sans fichier le
     * champ reçoit le texte comme d'habitude.
     */
    paste(event) {
        const files = Array.from(event.clipboardData?.files ?? []);

        if (files.length === 0) {
            return;
        }

        event.preventDefault();
        this.take(files.map((file) => this.named(file)));
    }

    hover(event) {
        if (!Array.from(event.dataTransfer?.types ?? []).includes('Files')) {
            return;
        }

        // Sans ce refus, le navigateur ouvrirait le fichier déposé à la place de la page.
        event.preventDefault();
        this.element.dataset.over = '';
    }

    leave(event) {
        if (!this.element.contains(event.relatedTarget)) {
            delete this.element.dataset.over;
        }
    }

    drop(event) {
        if (!Array.from(event.dataTransfer?.types ?? []).includes('Files')) {
            return;
        }

        event.preventDefault();
        delete this.element.dataset.over;
        this.take(Array.from(event.dataTransfer.files));
        this.inputTarget.focus();
    }

    unchoose(event) {
        const item = event.currentTarget.closest('li');
        const index = Array.from(this.chosenTarget.children).indexOf(item);

        if (index >= 0) {
            this.pending.splice(index, 1);
        }

        this.drawPending();
        this.inputTarget.focus();
    }

    take(files) {
        this.pending.push(...files);
        this.drawPending();
    }

    /*
     * Un fichier de l'application se joint comme un fichier envoyé, mais seule sa référence part :
     * l'application le rouvre elle-même pour la réponse.
     */
    cite(event) {
        const { reference, name, format, url } = event.currentTarget.dataset;
        event.currentTarget.closest('details')?.removeAttribute('open');

        if (!this.pending.some((file) => file.reference === reference)) {
            this.take([{ reference, name, type: format ?? '', url: url || null }]);
        }

        this.inputTarget.focus();
    }

    drawPending() {
        this.chosenTarget.querySelectorAll('img[src^="blob:"]').forEach((thumb) => URL.revokeObjectURL(thumb.src));
        this.chosenTarget.replaceChildren(...this.pending.map((file) => {
            if (file.type.startsWith('image/') && (!file.reference || file.url)) {
                const item = this.chosenImageTemplateTarget.content.firstElementChild.cloneNode(true);
                const thumb = item.querySelector('[data-slot="thumb"]');
                thumb.src = file.reference ? file.url : URL.createObjectURL(file);
                thumb.alt = file.name;

                return item;
            }

            const item = this.chosenTemplateTarget.content.firstElementChild.cloneNode(true);
            item.querySelector('[data-slot="name"]').textContent = file.name;

            return item;
        }));
        this.chosenTarget.hidden = this.pending.length === 0;
        this.refresh();
    }

    /*
     * Le presse-papier ne transporte pas de nom : le navigateur en invente un, le même pour
     * tous — « image.png ». L'heure de la capture en donne un qui se distingue des autres.
     */
    named(file) {
        if (!/^(image\.\w+)?$/.test(file.name)) {
            return file;
        }

        const now = new Date();
        const pad = (number) => String(number).padStart(2, '0');
        const extension = (file.type.split('/')[1] ?? 'png').replace('jpeg', 'jpg');

        return new File([file], `capture-${now.getFullYear()}${pad(now.getMonth() + 1)}${pad(now.getDate())}-${pad(now.getHours())}${pad(now.getMinutes())}${pad(now.getSeconds())}.${extension}`, { type: file.type });
    }

    refresh() {
        this.sendButtonTarget.disabled = this.busy || (this.inputTarget.value.trim() === '' && this.pending.length === 0);

        if (this.hasStopButtonTarget) {
            this.sendButtonTarget.hidden = this.busy;
            this.stopButtonTarget.hidden = !this.busy;
            this.stopButtonTarget.disabled = false;
        }
    }

    /*
     * Une piste ou une réponse proposée part comme si la personne l'avait écrite ; les autres
     * réponses de la même question s'effacent.
     */
    pick(event) {
        if (this.busy) {
            return;
        }

        event.currentTarget.closest('[data-slot="choices"]')?.replaceChildren();
        this.inputTarget.value = event.params.text;
        this.refresh();
        this.formTarget.requestSubmit();
    }

    /*
     * Le texte d'une réponse part dans le presse-papiers ; le bouton dit, un instant, que c'est fait.
     */
    async copy(event) {
        const button = event.currentTarget;
        const text = button.closest('.app-chat-body')?.querySelector('[data-slot="text"]')?.innerText ?? '';

        try {
            await navigator.clipboard.writeText(text.trim());
        } catch {
            return;
        }

        const label = button.getAttribute('aria-label');
        button.setAttribute('aria-label', button.dataset.done);
        button.dataset.tooltip = button.dataset.done;
        window.setTimeout(() => {
            button.setAttribute('aria-label', label);
            button.dataset.tooltip = label;
        }, 2000);
    }

    async stop() {
        if (!this.busy || this.conversationValue === '') {
            return;
        }

        this.stopButtonTarget.disabled = true;
        const body = new FormData();
        body.append('_token', this.tokenValue);

        try {
            await fetch(this.stopUrlValue.replace(PLACEHOLDER, this.conversationValue), { method: 'POST', body });
        } catch {
            this.stopButtonTarget.disabled = false;
        }
    }

    // L'allure choisie se lit sur le déclencheur, et le menu se referme.
    pace(event) {
        const input = event.currentTarget;
        const menu = input.closest('details');

        this.paceLabelTargets.forEach((label) => {
            label.textContent = input.dataset.label;
        });

        if (menu) {
            menu.querySelector('summary')?.setAttribute('aria-label', `Allure de la réponse : ${input.dataset.label}`);
            menu.open = false;
        }
    }

    retry() {
        if (this.busy || this.conversationValue === '') {
            return;
        }

        const body = new FormData();
        body.append('_token', this.tokenValue);
        this.stream(fetch(this.retryUrlValue.replace(PLACEHOLDER, this.conversationValue), { method: 'POST', body, headers: { Accept: 'text/event-stream' } }));
    }

    /*
     * Une réponse se fait sans cette page : le fil se relit jusqu'à ce que l'étape disparaisse,
     * puis il remplace celui qui est montré.
     */
    followIfAnswering() {
        if (this.busy || !this.hasStepTarget || this.stepTarget.hidden || this.conversationValue === '') {
            return;
        }

        this.setBusy(true);
        this.startClock();
        const query = new URLSearchParams({ conversation: this.conversationValue });

        if (this.subjectValue !== '') {
            query.set('subject', this.subjectValue);
        }

        const followed = this.conversationValue;
        this.following = window.setInterval(async () => {
            try {
                const response = await fetch(`${this.threadUrlValue}?${query}`, { headers: { Accept: 'text/html' } });

                if (!response.ok || followed !== this.conversationValue) {
                    return;
                }

                const html = await response.text();
                const step = new DOMParser().parseFromString(html, 'text/html').querySelector('[data-synapse-chat-target="step"]');

                if (step && !step.hidden) {
                    this.stepLabelTarget.textContent = step.querySelector('[data-synapse-chat-target="stepLabel"]')?.textContent ?? '';
                    return;
                }

                this.unfollow();
                this.bodyTarget.innerHTML = html;
                this.fillBack();
                this.setBusy(false);
                this.scrollDown();
                this.announce({ ending: 'followed', made: 0 });
            } catch {
                // Le fil se relira au prochain tour.
            }
        }, FOLLOW_EVERY);
    }

    unfollow() {
        if (this.following) {
            window.clearInterval(this.following);
            this.following = null;
            this.stopClock();
        }
    }

    startClock() {
        this.stopClock();

        if (!this.hasStepTimeTarget) {
            return;
        }

        const started = Date.now();
        this.stepTimeTarget.hidden = true;
        this.clock = window.setInterval(() => {
            const seconds = Math.round((Date.now() - started) / 1000);

            if (seconds >= TIME_AFTER) {
                this.stepTimeTarget.textContent = this.stepTimeTarget.dataset.format.replace('%s', String(seconds));
                this.stepTimeTarget.hidden = false;
            }
        }, 1000);
    }

    stopClock() {
        if (this.clock) {
            window.clearInterval(this.clock);
            this.clock = null;
        }

        if (this.hasStepTimeTarget) {
            this.stepTimeTarget.hidden = true;
        }
    }

    announce(detail) {
        window.dispatchEvent(new CustomEvent('synapse:answered', { detail: { conversation: this.conversationValue, ...detail } }));
    }

    // La dictée : ce que le navigateur entend s'écrit dans la saisie, et le message part seul à la
    // fin, marqué comme dicté. Un second appui l'arrête.
    dictate() {
        if (this.listening) {
            this.listening.stop();

            return;
        }

        const listening = new Recognition();
        const before = this.inputTarget.value.trim();
        let heard = '';

        listening.lang = document.documentElement.lang || 'fr-FR';
        listening.interimResults = true;
        listening.onresult = (event) => {
            heard = [...event.results].map((result) => result[0].transcript).join(' ').trim();
            this.inputTarget.value = [before, heard].filter((part) => part !== '').join(' ');
            this.typed();
        };
        listening.onend = () => {
            this.listening = null;
            this.micButtonTarget.setAttribute('aria-pressed', 'false');

            if (heard !== '' && this.hasSpokenFieldTarget) {
                this.spokenFieldTarget.value = '1';
                this.formTarget.requestSubmit();
            } else if (this.free) {
                // Un silence met fin aux mains libres : le micro ne reste pas ouvert pour rien.
                this.handsFree();
            }
        };
        listening.onerror = () => {
            heard = '';
        };

        this.silence();
        this.listening = listening;
        this.micButtonTarget.setAttribute('aria-pressed', 'true');
        listening.start();
    }

    // Les mains libres : le micro se rouvre après chaque réponse. Avec un mot de réveil, l'écoute
    // reste ouverte, et seule une phrase qui le porte part ; sans lui, une dictée par réponse.
    handsFree() {
        this.free = !this.free;
        this.handsFreeButtonTarget.setAttribute('aria-pressed', this.free ? 'true' : 'false');

        if (this.free) {
            this.listenAgain();
        } else {
            this.listening?.abort();
        }
    }

    listenAgain() {
        if (!this.free || this.busy || this.listening || this.speaking) {
            return;
        }

        if ((this.handsFreeButtonTarget.dataset.wakeWord ?? '').trim() === '') {
            this.dictate();

            return;
        }

        this.watch(this.handsFreeButtonTarget.dataset.wakeWord);
    }

    // La veille : l'écoute continue, et ce qui suit le mot de réveil est la question.
    watch(word) {
        const watching = new Recognition();

        watching.lang = document.documentElement.lang || 'fr-FR';
        watching.continuous = true;
        watching.onresult = (event) => {
            for (let i = event.resultIndex; i < event.results.length; i += 1) {
                const asked = event.results[i].isFinal ? afterTheWord(event.results[i][0].transcript, word) : null;

                if (asked) {
                    this.inputTarget.value = asked;
                    this.typed();
                    this.spokenFieldTarget.value = '1';
                    watching.abort();
                    this.formTarget.requestSubmit();

                    return;
                }
            }
        };
        watching.onend = () => {
            this.listening = null;
            window.setTimeout(() => this.listenAgain(), 300);
        };

        this.listening = watching;
        watching.start();
    }

    // La phrase courte d'une réponse à un message dicté, lue à voix haute.
    async speak(text) {
        if (!this.hasMicButtonTarget) {
            return;
        }

        const body = new FormData();
        body.append('_token', this.formTarget.querySelector('[name="_token"]').value);
        body.append('text', text);
        const done = () => {
            this.speaking = false;
            this.listenAgain();
        };

        this.speaking = true;

        try {
            const response = await fetch(this.micButtonTarget.dataset.speechUrl, { method: 'POST', body });

            if (!response.ok) {
                done();

                return;
            }

            this.silence();
            this.voice = new Audio(URL.createObjectURL(await response.blob()));
            this.voice.addEventListener('ended', done);
            await this.voice.play();
        } catch {
            // Une lecture qui échoue laisse la réponse écrite, qui suffit.
            this.voice = null;
            done();
        }
    }

    silence() {
        if (this.voice) {
            this.voice.pause();
            URL.revokeObjectURL(this.voice.src);
            this.voice = null;
        }
    }

    send(event) {
        event.preventDefault();

        const text = this.inputTarget.value.trim();
        const files = [...this.pending];

        if (this.busy || (text === '' && files.length === 0)) {
            return;
        }

        const body = new FormData(this.formTarget);
        files.forEach((file) => (file.reference ? body.append('references[]', file.reference) : body.append('files[]', file, file.name)));
        this.speakNext = body.get('spoken') === '1';

        if (this.hasSpokenFieldTarget) {
            this.spokenFieldTarget.value = '0';
        }

        this.silence();
        this.listening?.abort();

        const bubble = this.bubble(this.mineTemplateTarget);
        bubble.querySelector('[data-slot="text"]').textContent = text;
        this.fillFiles(bubble, files);

        this.inputTarget.value = '';
        this.pending = [];
        this.drawPending();
        this.grow();
        this.forgetDraft();

        this.stream(fetch(this.formTarget.action, { method: 'POST', body, headers: { Accept: 'text/event-stream' } }), () => {
            // Refusé avant d'être lu : le message n'a pas été gardé, il revient dans la saisie.
            bubble.remove();
            this.inputTarget.value = text;
            this.pending = files;
            this.drawPending();
            this.grow();
            this.keepDraft();
        });
    }

    /*
     * Ce qui est écrit et pas encore envoyé se garde dans le navigateur, par conversation. Un
     * navigateur qui refuse d'écrire — navigation privée, quota — n'empêche pas d'envoyer.
     */
    keepDraft() {
        try {
            const text = this.inputTarget.value;
            text.trim() === '' ? localStorage.removeItem(this.draftKey()) : localStorage.setItem(this.draftKey(), text);
        } catch {
            // Le brouillon ne se garde pas ; le message, lui, part quand même.
        }
    }

    restoreDraft() {
        try {
            const text = localStorage.getItem(this.draftKey());

            if (text && this.inputTarget.value === '') {
                this.inputTarget.value = text;
                this.grow();
            }
        } catch {
            // Rien à reprendre : le champ reste vide.
        }

        this.refresh();
    }

    forgetDraft() {
        try {
            localStorage.removeItem(this.draftKey());
        } catch {
            // Rien n'avait été gardé.
        }
    }

    draftKey() {
        return `synapse-draft:${this.subjectValue}:${this.conversationValue}`;
    }

    accept(event) {
        this.decide(event, true);
    }

    refuse(event) {
        this.decide(event, false);
    }

    decide(event, accepted) {
        const card = event.currentTarget.closest('[data-gesture]');

        if (this.busy || !card) {
            return;
        }

        card.dataset.decision = accepted ? '1' : '0';
        card.querySelector('[data-slot="actions"]').hidden = true;
        card.querySelector(`[data-slot="${accepted ? 'accepted' : 'refused'}"]`).hidden = false;

        const waiting = this.gestureTargets.filter((gesture) => !('sent' in gesture.dataset));

        if (waiting.some((gesture) => !('decision' in gesture.dataset))) {
            return;
        }

        const body = new FormData();
        body.append('_token', this.tokenValue);
        waiting.forEach((gesture) => {
            body.append(`decisions[${gesture.dataset.gesture}]`, gesture.dataset.decision);
            gesture.dataset.sent = '';
        });

        this.stream(fetch(this.decideUrlValue.replace(PLACEHOLDER, this.conversationValue), { method: 'POST', body, headers: { Accept: 'text/event-stream' } }));
    }

    async open(event) {
        event.preventDefault();

        if (this.busy && !this.following) {
            return;
        }

        this.unfollow();
        this.setBusy(false);
        const link = event.currentTarget;
        const conversation = link.dataset.conversation ?? '';
        const query = new URLSearchParams();

        if (this.subjectValue !== '') {
            query.set('subject', this.subjectValue);
        }

        conversation === '' ? query.set('fresh', '1') : query.set('conversation', conversation);

        try {
            const response = await fetch(`${this.threadUrlValue}?${query}`, { headers: { Accept: 'text/html' } });

            if (!response.ok) {
                throw new Error(String(response.status));
            }

            this.bodyTarget.innerHTML = await response.text();
        } catch {
            window.location.assign(link.href);
            return;
        }

        this.conversationValue = conversation;
        this.markCurrent();

        this.drawerTargets.forEach((drawer) => {
            drawer.open = false;
        });

        if (this.element.dataset.form === 'page') {
            history.replaceState(null, '', link.href);
        }

        this.fillBack();
        this.pending = [];
        this.restoreDraft();
        this.scrollDown();
        this.inputTarget.focus();
        this.followIfAnswering();
    }

    toggle() {
        this.show(this.panelTarget.hidden);
    }

    show(open, focus = true) {
        this.panelTarget.hidden = !open;
        // Sur un grand écran, la page se range à côté du panneau ouvert plutôt que dessous.
        document.documentElement.toggleAttribute('data-synapse-panel', open);
        sessionStorage.setItem(this.panelKey(), open ? 'open' : 'closed');
        window.dispatchEvent(new CustomEvent('synapse:panel', { detail: { panel: this.panelTarget.id, open } }));

        if (!focus) {
            return;
        }

        if (open) {
            this.scrollDown();
            this.inputTarget.focus();
        } else {
            document.querySelector(`[aria-controls="${this.panelTarget.id}"]`)?.focus();
        }
    }

    async stream(request, refused = null) {
        this.setBusy(true);
        this.startClock();
        this.errorTarget.hidden = true;

        if (this.hasBlankTarget) {
            this.blankTarget.remove();
        }

        this.scrollDown();

        const state = { bubble: null, text: '', finished: false };

        try {
            const response = await request;
            const conversation = response.headers.get('Synapse-Conversation');

            if (conversation) {
                this.adopt(conversation);
            }

            if (!response.ok || !(response.headers.get('Content-Type') ?? '').includes('text/event-stream')) {
                this.fail(await this.refusal(response));
                refused?.();
                return;
            }

            const reader = response.body.getReader();
            const decoder = new TextDecoder();
            let buffer = '';

            for (;;) {
                const { value, done } = await reader.read();

                if (done) {
                    break;
                }

                buffer += decoder.decode(value, { stream: true });
                let cut;

                while ((cut = buffer.indexOf('\n\n')) !== -1) {
                    this.handle(this.parse(buffer.slice(0, cut)), state);
                    buffer = buffer.slice(cut + 2);
                }
            }

            if (!state.finished) {
                this.fail(this.offlineValue);
            }
        } catch {
            this.fail(this.offlineValue);
        } finally {
            this.stopClock();
            if (state.bubble && state.bubble.querySelector('[data-slot="text"]').innerHTML.trim() === '') {
                state.bubble.remove();
            }

            this.stepTarget.hidden = true;
            this.setBusy(false);
        }
    }

    parse(block) {
        let name = null;
        let data = '';

        block.split('\n').forEach((line) => {
            if (line.startsWith('event: ')) {
                name = line.slice(7);
            } else if (line.startsWith('data: ')) {
                data += line.slice(6);
            }
        });

        if (name === null) {
            return null;
        }

        try {
            return { name, data: JSON.parse(data) };
        } catch {
            return null;
        }
    }

    handle(event, state) {
        if (event === null) {
            return;
        }

        switch (event.name) {
            case 'step':
                this.stepLabelTarget.textContent = event.data.label;
                this.stepTarget.hidden = false;
                this.keepLast(this.stepTarget);
                break;
            case 'text':
                state.bubble ??= this.bubble(this.theirsTemplateTarget);
                state.text += event.data.text;
                state.bubble.querySelector('[data-slot="text"]').innerHTML = markdown.parse(withoutVoice(state.text));
                this.stepTarget.hidden = true;
                break;
            case 'done':
                state.finished = true;
                this.stepTarget.hidden = true;

                if ((event.data.html ?? '').trim() !== '' && (event.data.text ?? '').trim() !== '') {
                    state.bubble ??= this.bubble(this.theirsTemplateTarget);
                    state.bubble.querySelector('[data-slot="text"]').innerHTML = event.data.html;

                    state.bubble.querySelector('[data-slot="trace"]').innerHTML = event.data.trace ?? '';
                    state.bubble.querySelector('[data-slot="choices"]').innerHTML = event.data.choices ?? '';
                }

                (event.data.pending ?? []).forEach((gesture) => this.addGesture(gesture));

                if (this.speakNext && event.data.spoken) {
                    this.speak(event.data.spoken);
                }

                this.speakNext = false;

                if (event.data.title) {
                    this.retitle(event.data.title);
                }

                this.announce({ ending: event.data.ending, made: event.data.made ?? 0 });
                break;
            case 'error':
                state.finished = true;
                this.fail(event.data.message, true);
                break;
            default:
                break;
        }

        this.scrollDown();
    }

    adopt(conversation) {
        if (this.conversationValue === conversation) {
            return;
        }

        this.conversationValue = conversation;
        this.conversationFieldTarget.value = conversation;
        this.fresh = true;
    }

    async retitle(title) {
        const renamed = this.hasTitleTarget && this.titleTarget.textContent !== title;

        if (this.hasTitleTarget) {
            this.titleTarget.textContent = title;
        }

        if (!renamed && !this.fresh) {
            return;
        }

        const query = new URLSearchParams({ conversation: this.conversationValue });

        if (this.subjectValue !== '') {
            query.set('subject', this.subjectValue);
        }

        // Un fil qui vient de naître reçoit le menu qui le renomme et le jette, et la liste son nom.
        await Promise.all([
            this.replaceFrom(`${this.threadUrlValue}?${query}`, '[data-synapse-part="head"]'),
            this.hasListTarget ? this.replaceFrom(`${this.listUrlValue}?${query}`, '[data-synapse-part="list"]') : null,
        ]);
        this.fresh = false;
        this.fillBack();
    }

    async replaceFrom(url, selector) {
        try {
            const response = await fetch(url, { headers: { Accept: 'text/html' } });

            if (!response.ok) {
                return;
            }

            const found = new DOMParser().parseFromString(await response.text(), 'text/html').querySelector(selector);

            if (found) {
                this.element.querySelectorAll(selector).forEach((current) => current.replaceWith(document.importNode(found, true)));
            }
        } catch {
            // La page garde l'ancien nom : il se corrige au prochain chargement.
        }
    }

    addGesture(gesture) {
        const card = this.gestureTemplateTarget.content.firstElementChild.cloneNode(true);
        card.dataset.gesture = gesture.id;
        card.querySelector('[data-slot="description"]').textContent = gesture.description;
        this.stepTarget.before(card);
    }

    bubble(template) {
        const bubble = template.content.firstElementChild.cloneNode(true);
        this.stepTarget.before(bubble);

        return bubble;
    }

    /*
     * Le message vient de partir : un fichier envoyé n'a pas encore d'adresse, il se montre depuis
     * l'ordinateur de la personne jusqu'au prochain affichage du fil ; un fichier cité garde celle
     * que l'application lui donne.
     */
    fillFiles(bubble, files) {
        const list = bubble.querySelector('[data-slot="files"]');
        list.replaceChildren(...files.map((file) => {
            const url = file.reference ? file.url : URL.createObjectURL(file);
            const image = file.type.startsWith('image/') && url !== null;
            const item = (image ? this.imageTemplateTarget : this.fileTemplateTarget).content.firstElementChild.cloneNode(true);
            const link = item.querySelector('[data-slot="link"]');

            if (url !== null) {
                link.href = url;
                link.target = '_blank';
            }

            if (image) {
                item.querySelector('[data-slot="thumb"]').addEventListener('load', () => this.scrollDown(), { once: true });
                item.querySelector('[data-slot="thumb"]').src = url;
                item.querySelector('[data-slot="thumb"]').alt = file.name;
            } else {
                item.querySelector('[data-slot="name"]').textContent = file.name;
            }

            return item;
        }));
        list.hidden = files.length === 0;
    }

    async refusal(response) {
        try {
            const body = await response.json();

            return typeof body.message === 'string' ? body.message : this.offlineValue;
        } catch {
            return this.offlineValue;
        }
    }

    fail(message, retriable = false) {
        this.errorTextTarget.textContent = message;
        this.errorTarget.hidden = false;

        if (this.hasRetryTarget) {
            this.retryTarget.hidden = !retriable;
        }

        this.keepLast(this.errorTarget);
        this.scrollDown();
    }

    keepLast(element) {
        const templates = this.logTarget.querySelector('template');
        templates ? templates.before(element) : this.logTarget.append(element);
    }

    markCurrent() {
        this.element.querySelectorAll('a[data-conversation]').forEach((item) => {
            item.toggleAttribute('aria-current', false);

            if (item.dataset.conversation === this.conversationValue && this.conversationValue !== '') {
                item.setAttribute('aria-current', 'page');
            }
        });
    }

    setBusy(busy) {
        this.busy = busy;
        this.refresh();
        this.element.toggleAttribute('aria-busy', busy);

        if (!busy) {
            window.setTimeout(() => this.listenAgain(), 0);
        }
    }

    /*
     * Le bout du fil sous les yeux : le fil défile lui-même dans un panneau ou une fenêtre posée,
     * c'est la page qui défile en page entière.
     */
    scrollDown() {
        if (!this.hasLogTarget) {
            return;
        }

        if (['auto', 'scroll'].includes(getComputedStyle(this.logTarget).overflowY)) {
            this.logTarget.scrollTop = this.logTarget.scrollHeight;
        } else {
            window.scrollTo({ top: document.documentElement.scrollHeight });
        }
    }

    fillBack() {
        this.element.querySelectorAll('input[name="back"]').forEach((input) => {
            input.value = window.location.pathname + window.location.search;
        });
    }

    panelKey() {
        return `synapse-panel:${this.panelTarget.id}`;
    }
}
