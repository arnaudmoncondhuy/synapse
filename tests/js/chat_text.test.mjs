import { test } from 'node:test';
import assert from 'node:assert/strict';
import { eventOf, grown, shown, withoutVoice } from '../../public/chat_text.js';

test('le HTML que dicte la réponse s\'affiche en toutes lettres et ne s\'exécute pas', () => {
    const html = shown('Bonjour <script>alert(1)</script> et <img src=x onerror=alert(1)>');

    assert.ok(!html.includes('<script>'));
    assert.ok(!html.includes('<img'));
    assert.ok(html.includes('&lt;script&gt;'));
});

test('à aucun moment de son arrivée une réponse ne pose dans la page une balise qu\'elle dicte', () => {
    const trapped = ['code', 'pre', 'kbd', 'script'].flatMap((tag) => [
        `Exemple : <${tag}><img src=x onerror=run() alt=photo></${tag}> voilà.`,
        `Exemple : <${tag}> <img src=x onerror=run() </${tag}> voilà.`,
        `Exemple : \`<${tag}><img src="x" onerror="run()" alt="photo">\` voilà.`,
        `- un\n- **deux** <${tag}> <svg onload=run() `,
    ]);

    trapped.forEach((text) => {
        for (let length = 1; length <= text.length; length += 1) {
            assert.doesNotMatch(shown(text.slice(0, length)), /<(img|svg|script|kbd)/i, text.slice(0, length));
        }
    });
});

test('le texte ordinaire garde ses signes et ses entités, sans être recodé deux fois', () => {
    assert.equal(shown('Tom & Jerry &amp; co, 1 < 2 **gras** `a < b`'), '<p>Tom &amp; Jerry &amp; co, 1 &lt; 2 <strong>gras</strong> <code>a &lt; b</code></p>\n');
});

test('un lien qui lancerait du code perd son adresse, un lien ordinaire la garde', () => {
    assert.equal(shown('[clic](javascript:alert(1))'), '<p>clic</p>\n');
    assert.equal(shown('[le dossier](/dossiers/14)'), '<p><a href="/dossiers/14" rel="noopener noreferrer">le dossier</a></p>\n');
    assert.ok(!shown('[ailleurs](//pirate.example/x)').includes('href'), 'une adresse sans protocole vers un autre site ne passe pas');
});

test('une image se lit par son texte, sans qu\'aucune adresse ne se charge', () => {
    assert.equal(shown('![le plan](https://pirate.example/suivi.png)'), '<p>le plan</p>\n');
});

test('la phrase écrite pour être dite ne s\'affiche pas, même pas encore refermée', () => {
    assert.equal(withoutVoice('<voix>Bonjour Anne.</voix>\nBonjour **Anne**.'), 'Bonjour **Anne**.');
    assert.equal(withoutVoice('Texte. <voix>Bonjour An'), 'Texte. ');
});

test('un événement du flux se lit par son nom et ses données, et un bloc illisible ne donne rien', () => {
    assert.deepEqual(eventOf('event: text\ndata: {"text":"Bon"}'), { name: 'text', data: { text: 'Bon' } });
    assert.deepEqual(eventOf('event: done\ndata: {"a":\ndata: 1}'), { name: 'done', data: { a: 1 } });
    assert.equal(eventOf(': battement'), null);
    assert.equal(eventOf('event: text\ndata: {coupé'), null);
});

test('un morceau s\'ajoute au texte reçu, ou le remplace quand la réponse a recommencé', () => {
    assert.equal(grown('Voici ', { text: 'Paul.' }), 'Voici Paul.');
    assert.equal(grown('Une version perdue', { text: 'Une autre', fresh: true }), 'Une autre');
});
