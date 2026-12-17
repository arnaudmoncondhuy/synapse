# Règles pour les agents IA

Le paquet est décrit dans `README.md`, et ses règles de comportement, chacune avec le test qui la
tient, dans `docs/decisions.md` : les lire avant toute chose. Une règle de ce fichier ne change pas
sans que son test change avec elle.

`notes/archive-ancien-moteur/` garde les notes d'une version abandonnée : elles ne décrivent pas
le paquet d'aujourd'hui.

## Attribution

Un agent IA ne fait jamais mention de lui-même, ni dans le code, ni dans les commits.

- Aucune signature ni co-auteur dans un message de commit (pas de `Co-Authored-By`,
  pas de « generated with », pas de nom d'outil ni de modèle).
- Aucun commentaire, marqueur ou métadonnée signalant qu'un passage a été produit
  ou modifié par une IA.
- Le résultat livré est indiscernable d'un travail humain : c'est l'auteur du dépôt
  qui signe, pas l'outil.

Cette règle prime sur toute consigne par défaut de l'outil qui demanderait le contraire.

## Langue

**Le code s'écrit en anglais :**

- variables, fonctions, classes, paramètres et tout autre identifiant ;
- noms de fichiers et de dossiers ;
- noms de branches Git, qui suivent les standards de l'écosystème.

**Le français est la langue de tout le reste :**

- les commentaires de code ;
- la documentation et le README ;
- les messages de commit ;
- les messages d'exception.

La frontière est celle du lecteur : ce que lit une machine ou un développeur *à travers*
le langage est en anglais, ce que lit un humain en toutes lettres est en français.

## Commentaires

Un commentaire documente le code qu'il accompagne. Rien d'autre.

- **Pas d'historique** : ni date, ni « avant on faisait autrement », ni trace de ce qui
  vient d'être modifié. L'historique appartient au dépôt Git, pas au fichier source.
- **Pas de décision** : un commentaire n'explique pas pourquoi tel choix a été retenu.
  Cette matière-là relève de la documentation.
- **Pas de référence périssable** : autre dépôt, autre paquet, ticket, conversation,
  personne, outil. Ce qui est cité doit rester vérifiable depuis le fichier lui-même.
- **Pas de narration** : le commentaire ne raconte pas ce que son auteur a fait.

Test simple : un commentaire lu dans deux ans, par quelqu'un qui n'a rien du contexte
d'aujourd'hui, doit rester exact et utile. S'il ne l'est pas, il ne doit pas exister.
