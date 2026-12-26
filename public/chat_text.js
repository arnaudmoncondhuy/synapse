import { Marked } from './vendor/marked.js';

/*
 * Ce que la fenêtre de discussion fait du texte qu'elle reçoit, sans rien toucher à la page : la
 * réponse mise en forme pendant son arrivée, et les événements lus dans le flux du serveur.
 */

const SAFE_LINK = /^(https?:|mailto:|\/(?!\/)|#)/i;

/**
 * La réponse sans la phrase écrite pour être dite ; tant que sa balise n'est pas refermée, ce qui
 * la suit est encore cette phrase, et ne s'affiche pas.
 */
export const withoutVoice = (text) => text
    .replace(/<voix>[\s\S]*?<\/voix>\s*/, '')
    .replace(/<voix>[\s\S]*$/, '')
    .replace(/<\/?voix>/g, '');

export const escape = (text) => String(text).replace(/[&<>"']/g, (character) => ({
    '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;',
}[character]));

/** Le texte protégé, sans recoder les entités déjà écrites (`&amp;`, `&lt;`…). */
const escapeText = (text) => String(text).replace(/[<>"']|&(?!(?:#\d{1,7}|#[Xx][a-fA-F0-9]{1,6}|\w+);)/g, escape);

/*
 * Rien de ce que dit la réponse ne s'exécute ni ne se charge : le HTML s'affiche en toutes
 * lettres, un lien qui lancerait du code perd son adresse, et une image se lit par son texte —
 * charger l'image d'une adresse dictée par la réponse enverrait une requête que personne n'a
 * voulue. Le texte ordinaire se protège aussi : après une balise `<code>` ou `<pre>` écrite dans une
 * phrase, marked rend tel quel ce qu'il prend pour du texte, une balise pas encore refermée comprise.
 */
const markdown = new Marked({
    gfm: true,
    breaks: false,
    renderer: {
        html(token) {
            return escape(token.text ?? token.raw ?? '');
        },
        text(token) {
            return token.tokens ? this.parser.parseInline(token.tokens) : escapeText(token.text);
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

/** La réponse telle qu'elle s'affiche pendant son arrivée. */
export const shown = (text) => markdown.parse(withoutVoice(text));

/** Le texte reçu jusqu'ici, avec ce morceau : à la suite, ou à la place de tout quand il est `fresh`. */
export const grown = (text, piece) => (piece.fresh ? piece.text : text + piece.text);

/**
 * Un événement du flux du serveur, `event:` puis `data:` en JSON ; nul quand le bloc n'en est pas
 * un, ou que ses données ne se lisent pas.
 */
export const eventOf = (block) => {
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
};
