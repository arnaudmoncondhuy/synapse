import { test } from 'node:test';
import assert from 'node:assert/strict';
import { eventOf, shown, withoutVoice } from '../../public/chat_text.js';

test('le HTML que dicte la réponse s\'affiche en toutes lettres et ne s\'exécute pas', () => {
    const html = shown('Bonjour <script>alert(1)</script> et <img src=x onerror=alert(1)>');

    assert.ok(!html.includes('<script>'));
    assert.ok(!html.includes('<img'));
    assert.ok(html.includes('&lt;script&gt;'));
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
