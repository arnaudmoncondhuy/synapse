# Synapse

Un moteur d'agent pour les applications Symfony : des assistants avec qui l'on converse, et des
travaux de fond lancés par un événement. Tout ce que fait un agent est écrit dans un fil, en base :
un travail interrompu reprend là où il en était.

> **En construction.** Le paquet ne contient encore que son point de montage. Rien n'est à
> installer dans une application pour l'instant.

## Ce que le paquet garantira

| Garantie | Comment |
|---|---|
| Un travail coupé reprend sans rien refaire | chaque pas est écrit avant et après chaque geste |
| Aucune action sans droit | chaque outil appelle un cas d'usage de l'application, sous l'identité de celui pour qui l'agent travaille |
| Une action risquée attend une personne | l'agent propose, la personne exécute dans sa propre requête |
| Ce qui est mal déclaré empêche l'application de démarrer | des refus de compilation, avec le remède |
| N'importe quel modèle | tout appel passe par Symfony AI |

## Ce qu'il ne fait pas

Aucun écran, aucun client de modèle, aucun déclencheur, aucune règle métier : l'application
garde les siens.

## Dépendances

| Paquet | Pourquoi |
|---|---|
| `symfony/ai-platform`, `symfony/ai-agent` | l'appel des modèles, les messages, la déclaration des outils ; en version 1.0 bêta |
| `symfony/config`, `symfony/dependency-injection`, `symfony/http-kernel` | la classe de bundle et ses refus de compilation |

## Qualité

```bash
composer install
./check.sh          # toutes les étapes, bilan à la fin
./qa/cs-fix.sh      # applique les corrections de style
```

## Licence

MIT.
