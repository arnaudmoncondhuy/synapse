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
            summarize_above: 100000     # en tokens : au-delà, le début du fil est résumé
            thinking: medium            # low, medium ou high : combien le modèle réfléchit avant de répondre

    agents:
        return_desk:
            instructions: 'agents/return-desk.md'
            tier: standard
            tools: [search_catalog, list_loans_of_book, return_book]
            ceiling: { cost: 0.05, steps: 12, minutes: 3 }
            acts_as: 'return-desk'
            daily_ceiling: { runs: 200, cost: 2.00 }
            approval: { for: writes, hours: 48 }
```

`thinking` se dit par cran, et se redit sur un agent quand le sien doit différer. Les trois niveaux
sont les mêmes pour tous les modèles ; le moteur les traduit pour Gemini, et une application ajoute
la traduction d'une autre famille en nommant une classe sous `synapse.thinking_dialects` (contrat
`ThinkingDialect`). Demander un niveau à un modèle qu'aucune classe ne sait traduire empêche de démarrer.

Une fiche de méthode est un texte que l'agent ouvre quand il en a besoin. Le modèle n'en garde
sous les yeux que la ligne de présentation ; le moteur lui offre l'outil `open_skill` pour la lire :

```yaml
synapse:
    skills:
        late_return:
            file: 'skills/late-return.md'
            summary: 'Que faire quand un livre revient après sa date de retour.'

    agents:
        return_desk:
            skills: [late_return]
```

Un agent peut tenir des notes, qu'il écrit lui-même et retrouve d'un fil à l'autre, et recevoir de
l'application ce qu'elle sait du sujet du fil :

```yaml
        desk:
            memory: { per: owner }                  # ou agent, ou subject
            briefing: App\Agent\MemberBriefing      # un service qui tient le contrat Briefing
```

Le sommaire des notes et le contexte du sujet sont lus quand la demande est posée, et enregistrés
avec elle : le fil dit ce que l'agent savait. Le moteur offre à l'agent les outils `write_note` et
`read_note`, qui n'attendent l'accord de personne.

Un agent peut confier une tâche à un autre. Le travail confié tourne sur un fil à part, au nom du
même acteur, et ne rend que son compte rendu ; ce qu'il dépense compte dans le plafond de celui qui
délègue :

```yaml
        coordinator:
            delegates_to: [librarian]

        librarian:
            purpose: 'Cherche dans le catalogue et lit les fiches des livres.'
```

`approval` est la règle d'accord de l'agent, obligatoire dès qu'un de ses outils écrit : `nothing`
(il agit seul), `destructive` (ce qui ne se rattrape pas attend une personne) ou `writes` (toute
écriture attend une personne). `hours` est le temps laissé à la décision.

L'application lance un travail, puis le mène sur place ou le confie à la file :

```php
// Une conversation, au nom de la personne qui parle.
$run = $synapse->start('librarian', $question, Actor::person($accountId), $threadId);
$run = $synapse->drive($run->id, $onProgress);

// Une tâche de fond : le même événement reçu deux fois ne lance qu'un travail.
$run = $synapse->start('return_desk', 'Le livre « Germinal » vient d\'être rendu.', key: 'drop:'.$dropId);
$synapse->defer($run->id);
```

Un geste que la règle d'accord réserve à une personne ne part pas : le travail s'arrête, et
l'application est prévenue par l'événement `ApprovalRequested`. La décision se rend dans la requête
de la personne, sous sa session :

```php
$approval = $synapse->approvalOf($runId);          // l'outil, ses arguments, l'échéance

$run = $synapse->approve($runId, $approval->request);                    // le geste part, avec ses droits à elle
$run = $synapse->refuse($runId, $approval->request, 'Pas ce livre-là.'); // rien n'est fait, le modèle l'apprend

$synapse->defer($run->id);                         // ou drive() : le modèle lit le résultat et poursuit
```

Les arguments d'un outil sont souvent des identifiants. Un outil qui tient le contrat
`DescribesGesture` dit son geste en une phrase, que la personne lit dans `$approval->gesture`.

## Ce que le paquet garantit

| Garantie | Comment |
|---|---|
| Un travail coupé reprend sans rien refaire | chaque pas est écrit avant et après chaque geste ; une écriture interrompue n'est jamais rejouée seule |
| Un travail n'est mené que par un programme à la fois | un bail, pris en une requête et prolongé à chaque pas ; qui le perd s'arrête sans rien écrire |
| Un travail abandonné est repris | `synapse:runs:recover`, à lancer à intervalle régulier ; la même commande annule les accords restés sans réponse |
| Un événement reçu deux fois ne lance qu'un travail | une clé unique par agent |
| Aucune action sans droit | le moteur agit sous l'identité de l'acteur ; les droits d'un outil se déduisent des cas d'usage qu'il reçoit |
| Un geste sensible attend une personne | la règle d'accord de l'agent ; qui accorde exécute, sous son identité et avec ses droits ; sans réponse dans le délai, le geste n'est pas fait et le travail est annulé |
| Un refus s'explique | arguments à corriger, droit qui manque, règle du métier, panne : quatre réponses que le modèle distingue |
| Un fil ne grossit pas sans fin | au-delà du seuil de son cran, le début du fil est résumé en une ligne ; les lignes résumées restent en base, la fin du fil et la demande en cours sont gardées mot pour mot |
| L'heure est celle qu'on lui donne | tout ce que le moteur date vient du service `synapse.clock` : une application le remplace pour rejouer un jour donné |
| Le fournisseur peut garder le début en cache | ce que le modèle reçoit ne dépend que du fil : consigne, outils, résumé, puis les messages dans leur ordre ; chaque demande porte l'heure où elle a été posée |
| Une tâche large ne remplit pas le fil | l'outil `delegate` du moteur : le travail confié a son fil, et seul son compte rendu revient ; rejoué après une coupure, l'appel retrouve le même travail |
| Aucun travail sans borne | plafonds de coût, de pas et de durée par travail ; plafond du jour pour un agent qui se déclenche seul |
| N'importe quel modèle | tout appel passe par Symfony AI |

## Ce qui empêche l'application de démarrer

Un agent qui nomme un cran, une consigne ou un outil qui n'existe pas ; un cran sans prix ; un
agent sans plafond ; un agent à compte de service sans plafond du jour ; un outil qui ne dit pas
s'il lit ou s'il écrit ; un agent qui nomme une fiche qui n'existe pas ; un agent qui tient des
notes sans magasin où les ranger ; un agent qui délègue à un agent inconnu, à lui-même, à un agent qui
ne dit pas ce qu'il fait ou dont des gestes attendent une personne ; un agent qui écrit sans règle d'accord, ou qui fait attendre sans dire
combien de temps ; l'absence de magasin pour les fils ; l'absence de juge des droits. Chaque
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

Trois ponts se montent seuls quand leur paquet est installé : les magasins en base, pour les fils
et pour les notes (`doctrine/doctrine-bundle`), le juge des droits (`arnaudmoncondhuy/authorization`)
et la file (`symfony/messenger`). Une application qui fait autrement déclare son propre service sous
le contrat : `ThreadStore`, `NoteStore`, `Gate`, `RunQueue`.

## Qualité

```bash
composer install
./check.sh          # toutes les étapes, bilan à la fin
./qa/cs-fix.sh      # applique les corrections de style
```

## Licence

MIT.
