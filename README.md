# Synapse

Un moteur d'agent pour les applications Symfony : des assistants avec qui l'on converse, et des
travaux de fond lancés par un événement. Tout ce que fait un agent est écrit dans un fil, en base :
un travail interrompu reprend là où il en était.

> **En construction.** Le paquet change encore d'une semaine à l'autre, et s'appuie sur Symfony AI
> en version 1.0 bêta.

## Un exemple

Un outil est un outil de Symfony AI, qui reçoit un cas d'usage de l'application et dit son effet :

```php
#[AsTool(
    name: 'return_book',
    description: 'Enregistre le retour d\'un emprunt. Rend l\'emprunt, avec sa date de retour.',
    effectHints: new ToolEffectHints(readOnlyHint: false, destructiveHint: false),
)]
final readonly class ReturnBookTool
{
    public function __construct(private ReturnBookUseCase $returnBook)
    {
    }

    /**
     * @param string $loanId l'identifiant de l'emprunt
     *
     * @return array<string, mixed>
     */
    public function __invoke(string $loanId): array
    {
        return ($this->returnBook)($loanId)->toArray();
    }
}
```

Un agent se déclare dans la configuration, avec son cran de modèle et ses plafonds :

```yaml
synapse:
    tiers:
        standard:
            model: 'gemini-3.8-flash'
            price: { input: 0.75, cached: 0.075, output: 3.75 }

    agents:
        return_desk:
            instructions: 'agents/return-desk.md'
            tier: standard
            tools: [search_catalog, list_loans_of_book, return_book]
            ceiling: { cost: 0.05, steps: 12, minutes: 3 }
            acts_as: 'return-desk'
            daily_ceiling: { runs: 200, cost: 2.00 }
```

L'application lance un travail, puis le mène sur place ou le confie à la file :

```php
// Une conversation, au nom de la personne qui parle.
$run = $synapse->start('librarian', $question, Actor::person($accountId), $threadId);
$run = $synapse->drive($run->id, $onProgress);

// Une tâche de fond : le même événement reçu deux fois ne lance qu'un travail.
$run = $synapse->start('return_desk', 'Le livre « Germinal » vient d\'être rendu.', key: 'drop:'.$dropId);
$synapse->defer($run->id);
```

## Ce que le paquet garantit

| Garantie | Comment |
|---|---|
| Un travail coupé reprend sans rien refaire | chaque pas est écrit avant et après chaque geste ; une écriture interrompue n'est jamais rejouée seule |
| Un travail n'est mené que par un programme à la fois | un bail, pris en une requête et prolongé à chaque pas ; qui le perd s'arrête sans rien écrire |
| Un travail abandonné est repris | `synapse:runs:recover`, à lancer à intervalle régulier |
| Un événement reçu deux fois ne lance qu'un travail | une clé unique par agent |
| Aucune action sans droit | le moteur agit sous l'identité de l'acteur ; les droits d'un outil se déduisent des cas d'usage qu'il reçoit |
| Un refus s'explique | arguments à corriger, droit qui manque, règle du métier, panne : quatre réponses que le modèle distingue |
| Aucun travail sans borne | plafonds de coût, de pas et de durée par travail ; plafond du jour pour un agent qui se déclenche seul |
| N'importe quel modèle | tout appel passe par Symfony AI |

## Ce qui empêche l'application de démarrer

Un agent qui nomme un cran, une consigne ou un outil qui n'existe pas ; un cran sans prix ; un
agent sans plafond ; un agent à compte de service sans plafond du jour ; un outil qui ne dit pas
s'il lit ou s'il écrit ; l'absence de magasin pour les fils ; l'absence de juge des droits. Chaque
refus nomme toutes les fautes, et le remède.

## Ce qu'il ne fait pas

Aucun écran, aucun client de modèle, aucun déclencheur, aucune règle métier : l'application
garde les siens.

## Dépendances

| Paquet | Pourquoi |
|---|---|
| `symfony/ai-platform`, `symfony/ai-agent` | l'appel des modèles, les messages, la déclaration des outils ; en version 1.0 bêta |
| `symfony/config`, `symfony/dependency-injection`, `symfony/http-kernel` | la classe de bundle et ses refus de compilation |
| `symfony/clock`, `symfony/uid`, `symfony/serializer` | l'heure, les identifiants, l'enregistrement des messages |

Trois ponts se montent seuls quand leur paquet est installé : le magasin en base
(`doctrine/doctrine-bundle`), le juge des droits (`arnaudmoncondhuy/authorization`) et la file
(`symfony/messenger`). Une application qui fait autrement déclare son propre service sous le
contrat : `ThreadStore`, `Gate`, `RunQueue`.

## Qualité

```bash
composer install
./check.sh          # toutes les étapes, bilan à la fin
./qa/cs-fix.sh      # applique les corrections de style
```

## Licence

MIT.
