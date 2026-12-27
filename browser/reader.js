// Lit ce qu'une personne verrait d'une page, du haut de l'écran jusqu'en bas, dans les limites données.
//
// Rend { title, floating, text, more, elements }. Ce qui flotte par-dessus la page (bandeau, fenêtre) se
// lit à part, où qu'il soit dans le document. Un élément qu'on peut toucher est annoncé par « ⟦12⟧ » devant
// son texte ; il reste dans `touchables`, d'où le service le reprend. La page ne peut pas écrire ces deux
// crochets : ils sont retirés de tout ce qui vient d'elle.
({ limit, first, maxElements, maxAddress }) => {
    const TOUCHABLE = 'a[href], button, summary, input, [role=button], [role=link], [role=tab], [role=checkbox],'
        + '[role=radio], [role=switch], [role=menuitem], [role=option], [onclick]';
    const TOUCHABLE_INPUTS = ['submit', 'button', 'reset', 'image', 'checkbox', 'radio'];
    const SILENT = ['SCRIPT', 'STYLE', 'NOSCRIPT', 'TEMPLATE', 'TEXTAREA', 'IFRAME', 'OBJECT', 'VIDEO', 'AUDIO', 'CANVAS'];

    let page, floating, elements;

    // Un formulaire ou le document répond le champ qui porte le nom demandé : la propriété se lit au prototype.
    const own = (type, name, object) => Reflect.get(type.prototype, name, object);
    const body = own(Document, 'body', document);

    const flat = (text) => String(text ?? '').replace(/[⟦⟧]/g, '').replace(/\s+/g, ' ');
    const cut = (text, length) => text.trim().slice(0, length).toWellFormed();

    const write = (part, text, node) => {
        if (part.cut) {
            return;
        }
        const room = part.limit - part.text.length;
        part.text += text.slice(0, room);
        if (text.length > room) {
            part.cut = node;
        }
    };

    const breakLine = (part) => {
        // Un numéro reste sur la ligne du texte qu'il annonce.
        if (!part.cut && !/(^|\n|⟧ )$/.test(part.text)) {
            part.text = part.text.trimEnd() + '\n';
        }
    };

    // Déjà passé au-dessus de l'écran, ou rangé hors de la page à gauche.
    const isBehind = (rect) => rect.bottom <= 0 || rect.right <= 0;

    // Trop petit pour se voir : un texte réservé aux lecteurs d'écran, ou caché là.
    const isTiny = (element, style) => style.overflow !== 'visible' && style.display !== 'inline'
        && (element.clientWidth < 2 || element.clientHeight < 2);

    const isTouchable = (element, style, inherited) => {
        if (element.disabled || elements.length === maxElements) {
            return false;
        }
        if (element.tagName === 'INPUT') {
            return TOUCHABLE_INPUTS.includes(element.type);
        }
        return element.matches(TOUCHABLE)
            || (style.cursor === 'pointer' && !inherited && element.tagName !== 'LABEL' && !element.querySelector(TOUCHABLE));
    };

    const announce = (part, element) => {
        const mark = ` ⟦${first + elements.length}⟧ `;
        if (part.text.length + mark.length > part.limit) {
            part.cut = element;
            return null;
        }
        part.text += mark;
        const link = element.closest('a[href]');
        // L'adresse d'un lien dessiné en SVG est rangée un cran plus bas.
        const url = link && URL.parse(link.href.baseVal ?? link.href, document.baseURI)?.href;
        const entry = {
            number: first + elements.length,
            kind: link ? 'link' : 'button',
            label: '',
            ...(url?.length <= maxAddress && /^https?:/.test(url) && { url }),
            ...('checked' in element && { checked: element.checked }),
        };
        elements.push(entry);
        globalThis.touchables.push(element);
        return entry;
    };

    // Le nom d'un élément est le texte affiché après son numéro ; à défaut, celui que la page lui donne.
    const name = (entry, element, part, start) => {
        entry.label = cut(part.text.slice(start).replace(/\s*⟦\d+⟧\s*|\s+/g, ' '), 100);
        if (entry.label) {
            return;
        }
        const label = [...element.labels ?? []].map((label) => label.innerText).join(' ');
        const given = label || element.getAttribute('aria-label') || (element.tagName === 'INPUT' ? element.value : '') || element.title
            || [...element.querySelectorAll('img[alt], svg title')].map((image) => image.alt || image.textContent).join(' ');
        entry.label = cut(flat(given), 100);
        if (!label) {
            write(part, flat(given).slice(0, 200) + ' ', element);
        }
    };

    const walk = (node, part, inherited, isWrapped, isFixed) => {
        if (node instanceof Text) {
            const parent = own(Node, 'parentElement', node);
            if (!node.data.trim()) {
                // L'espace entre deux liens sépare leurs textes.
                write(part, /\S$/.test(part.text) ? ' ' : '', node);
                return;
            }
            if (part.cut || !parent
                || !Element.prototype.checkVisibility.call(parent, { visibilityProperty: true, opacityProperty: true })
                || parseFloat(getComputedStyle(parent).fontSize) < 4) {
                return;
            }
            const range = new Range();
            range.selectNodeContents(node);
            const rect = range.getBoundingClientRect();
            if (rect.width && !isBehind(rect)) {
                write(part, flat(node.data), parent);
            }
            return;
        }
        const isForm = node instanceof HTMLFormElement;
        if (!(node instanceof Element) || SILENT.includes(node.tagName)) {
            return;
        }

        const style = getComputedStyle(node);
        if (style.display === 'none' || (!isForm && isTiny(node, style))) {
            return;
        }
        if (style.position === 'fixed') {
            part = isWrapped && !isFixed ? part : floating;
            isFixed = true;
        }
        const isInline = style.display.startsWith('inline') || style.display === 'contents';
        if (!isInline || node.tagName === 'BR') {
            breakLine(part);
        }
        const pointer = inherited || style.cursor === 'pointer';
        const entry = !isForm && !part.cut && isTouchable(node, style, inherited) && node.checkVisibility({ visibilityProperty: true })
            && !isBehind(node.getBoundingClientRect()) && announce(part, node);
        const start = part.text.length;
        if (node.tagName === 'SELECT') {
            write(part, flat(node.selectedOptions[0]?.text) + ' ', node);
            return;
        }
        let children = own(Node, 'childNodes', node);
        const shadow = own(Element, 'shadowRoot', node);
        if (shadow) {
            children = shadow.childNodes;
        } else if (node.tagName === 'SLOT' && node.assignedNodes().length) {
            children = node.assignedNodes();
        }
        for (const child of children) {
            walk(child, part, pointer, isWrapped, isFixed);
        }
        if (entry) {
            name(entry, node, part, start);
        }
        if (!isInline) {
            breakLine(part);
        } else if (style.display !== 'inline') {
            write(part, ' ', node);
        }
    };

    const readAll = (isWrapped) => {
        page = { text: '', limit, cut: null };
        floating = { text: '', limit: limit / 2, cut: null };
        elements = [];
        globalThis.touchables = [];
        if (body && innerWidth > 1 && innerHeight > 1) {
            walk(body, page, false, isWrapped, false);
        }
    };
    readAll(false);
    if (!page.text.trim() && floating.text) {
        // Rien sous ce qui flotte : c'est une page tout entière dans une enveloppe fixe.
        readAll(true);
    }
    globalThis.next = page.cut;

    const tidy = (text) => text.replace(/[^\S\n]+/g, ' ').replace(/ ?\n ?/g, '\n').trim().toWellFormed();
    return {
        title: cut(flat(own(Document, 'title', document)), 300),
        floating: tidy(floating.text),
        text: tidy(page.text),
        more: Boolean(page.cut),
        elements,
    };
}
