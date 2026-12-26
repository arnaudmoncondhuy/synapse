# Règles pour les agents IA

Le paquet est décrit dans `README.md`, et ses règles de comportement, chacune avec le test qui la
tient, dans `docs/decisions.md` : les lire avant toute chose. Une règle de ce fichier ne change pas
sans que son test change avec elle.

`.local/archive-ancien-moteur/` garde les notes d'une version abandonnée : elles ne décrivent pas
le paquet d'aujourd'hui.

## Ce qui entre dans le paquet

Une fonction que deux applications au moins demandent entre dans le paquet, au lieu d'être écrite dans
chacune.

Sinon, une fonction ou une protection n'entre que si une application en a besoin, ou si un défaut réel a
été montré : un essai qui échoue, pas une supposition. Une idée « au cas où » se note, elle ne se
code pas. Dans le doute, demander avant d'écrire.

## Publier une version

Une version est une étiquette git `vX.Y.Z` sur `main`. Dès qu'elle est poussée, une application
peut l'installer, et le dépôt est public.

1. Écrire le lot avec ses tests. Chaque comportement nouveau ou changé a sa ligne dans
   `docs/decisions.md` et un test qui porte la règle dans son nom.
2. Écrire la note de la version dans `README.md`, « Brancher le paquet », étape 3, à la suite
   des autres : ce qui change dans les tables (ou « ne change aucune table »), puis ce qu'une
   application doit faire ou peut ignorer. Il n'y a pas de `CHANGELOG.md`.
3. `./check.sh` vert sur l'état final.
4. Commit en français, le numéro entre parenthèses à la fin du titre. Ne jamais ajouter un
   fichier `demo/.env.local*` : ils portent des clés.
5. S'arrêter là. Celui qui écrit le lot ne pose pas l'étiquette et n'envoie rien : la version
   est d'abord relue (« Sous-agents », ci-dessous).
6. Après la relecture : étiquette `vX.Y.Z`, puis envoi de `main` et de l'étiquette.

## Sous-agents

- **Avant chaque étiquette qui touche `src/`, `config/`, `templates/`, `public/` ou
  `composer.json`** : `relecteur-de-paquet`, sur les commits depuis la dernière étiquette. Lui
  donner le numéro visé, le but en une phrase, et dire si `./check.sh` est passé sur l'état final.
- **En même temps, si la version touche ce qui part vers un modèle ou vers internet, ce que le
  journal garde, un serveur MCP, l'API des applications ou ce qu'un compte voit d'un autre** :
  l'audit de sécurité de l'application d'où le lot est lancé, sur les mêmes commits.
- **Écrans** (pages de suivi, fenêtre de discussion) : pas d'agent propre. Un écran changé se
  regarde dans la démo, au navigateur piloté, avant d'être dit fait.
- Aucun agent ne corrige ni ne publie. Un défaut qu'un agent aurait dû voir se note en une
  ligne dans `.local/meta-agents/oublis.md`.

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
