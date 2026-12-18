import { test } from 'node:test';
import assert from 'node:assert/strict';
import { afterTheWord, wakesAt } from '../../public/wake_word.js';

test('le mot de réveil s\'entend malgré une lettre de travers, et ce qui le suit est la demande', () => {
    assert.equal(afterTheWord('Bazile, où en est le dossier 14 ?', 'Basile'), 'où en est le dossier 14 ?');
    assert.equal(afterTheWord('dis Basile : appelle Anne', 'Basile'), 'appelle Anne');
});

test('un mot court ne laisse passer aucune lettre de travers', () => {
    assert.equal(afterTheWord('Hugo, réveille-toi', 'Hugo'), 'réveille-toi');
    assert.equal(afterTheWord('Huge, réveille-toi', 'Hugo'), null);
});

test('plusieurs graphies réveillent chacune à elle seule, accents et majuscules oubliés', () => {
    assert.equal(afterTheWord('JARVIS lance la musique', 'Jarvis, Djarvis'), 'lance la musique');
    assert.equal(afterTheWord('Djarvisse lance la musique', 'Jarvis, Djarvis'), 'lance la musique');
    assert.equal(afterTheWord('Élodie, bonjour', 'elodie'), 'bonjour');
});

test('sans mot réglé, rien ne réveille, et une phrase sans le mot non plus', () => {
    assert.equal(wakesAt('Basile, bonjour', ''), -1);
    assert.equal(afterTheWord('bonjour à tous', 'Basile'), null);
});

test('la coupe tombe à la fin du mot entendu, jamais au milieu d\'un mot accentué', () => {
    assert.equal(afterTheWord('Hé Éléonore, dis-moi l\'heure', 'Eleonore'), 'dis-moi l\'heure');
});
