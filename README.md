# Synapse

Le tronc commun de l'IA des applications Symfony, bâti sur Symfony AI 1.0.

Une application ne parle jamais à un modèle directement : elle demande à la **porte unique**
(`Gateway`) de faire un appel pour un **usage** (« trier une note », « répondre dans la
discussion »). La porte choisit le modèle, ajoute les protections à la consigne, vérifie les
plafonds, envoie l'appel, puis l'écrit au journal avec son coût — quelle que soit son issue.

## Ce que le paquet fournit

- **La porte unique** : `ask()` pour une réponse entière, `stream()` pour une réponse en direct.
- **Le journal des appels** (`synapse_model_call`) : l'usage, le modèle, la zone, la durée,
  l'issue, les tokens par sorte, le coût dans la monnaie de la facture et dans celle des plafonds,
  le compte et l'objet concernés (des identifiants, jamais des noms ni des contenus).
- **Les plafonds de dépense par jour**, pour tous les usages et par usage.
- **Les réglages en base** (`synapse_settings_version`) : quel modèle tient chaque rôle, ses prix
  datés, les plafonds, les taux de change. Chaque enregistrement est une version complète, avec son
  auteur ; un réglage qui laisserait un appel sans modèle, sans prix ou sans taux est refusé.
- **Les protections** : un texte ajouté d'office à la fin de chaque consigne (`Safeguards`), le
  repérage des secrets (`SecretMask`), le retrait des informations cachées des photos
  (`ImageMetadata`).
- **Le client Google** dont le jeton se renouvelle avant son terme (`Bridge\Google\GoogleTokenHttpClient`).
- **L'assistant** (`Agent\Assistant`) : une réponse qui se sert d'outils, bornée en allers-retours
  et en dépense, avec un dernier tour honnête quand elle est arrêtée ; les gestes attendent l'accord
  de la personne.
- **Les outils communs** : fiches de méthode (`read_guide`), question à la personne
  (`ask_person`), signalement de ce qui manque (`report_missing`), créneaux libres
  (`find_free_slots`), création d'image (`generate_image`), relecture d'une pièce jointe que
  l'historique ne montre plus (`read_attachment`) ; un outil remet un fichier au modèle en
  répondant `Agent\ToolFiles` ; la recherche sur internet et la
  lecture de page se demandent au fournisseur (`Capability`).
- **Les fils de discussion** (`Conversation\Chat`, tables `synapse_conversation`,
  `synapse_conversation_message` et `synapse_conversation_attachment`) : chaque message et chaque
  réponse se gardent, appels d'outils compris ; les pièces jointes se rangent à part, se relisent
  entières pour chaque réponse et ne se lisent pas pour dessiner le fil ; la réponse se donne en direct, avec l'étape en cours ; une réponse qui attend un accord
  survit au rechargement de la page ; les fils longs se résument ; le titre vient du premier
  message.
- **La réponse en direct au navigateur** (`Bridge\Http\LiveAnswer`), en événements envoyés par le
  serveur, et **la relance d'un appel muet** (`Bridge\Http\StalledCallRelauncher`), à poser sur le
  client HTTP d'une plateforme.
- **Le serveur MCP** : les mêmes outils, avec les mêmes droits (`Bridge\Mcp\ToolboxMcpLoader`).
- **Des doublures pour les tests** de l'application (`Testing\InMemoryCallLog`,
  `Testing\InMemorySettingsStore`, `Testing\InMemoryMissingReports`, `Testing\InMemoryConversations`).

## Brancher le paquet

1. Déclarer les usages de l'application, dans une énumération dont chaque valeur est un texte :

   ```php
   enum AiPurpose: string implements \ArnaudMoncondhuy\Synapse\Purpose
   {
       case Sorting = 'sorting';
       case Chat = 'chat';

       public function role(): \ArnaudMoncondhuy\Synapse\Role
       {
           return match ($this) {
               self::Sorting => \ArnaudMoncondhuy\Synapse\Role::Light,
               self::Chat => \ArnaudMoncondhuy\Synapse\Role::Standard,
           };
       }
   }
   ```

2. Dire, dans `config/packages/synapse.yaml`, ce qui tient au code. Les plateformes sont les
   services de Symfony AI ; leurs clés restent dans le `.env`.

   ```yaml
   synapse:
       purposes: App\Ai\AiPurpose
       platforms: ['ai.platform.vertexai', 'ai.platform.anthropic']
   ```

3. Créer les tables par une migration de l'application (`doctrine:migrations:diff`).

4. Enregistrer les premiers réglages, puis vérifier :

   ```bash
   bin/console synapse:settings:import reglages.json --author="console:arnaud" --note="Premiers réglages"
   bin/console synapse:doctor
   ```

   Un fichier de réglages ressemble à ceci (les prix sont par million de tokens, au plein tarif,
   dans la monnaie de la facture du fournisseur ; les chiffres ci-dessous sont des exemples, les
   vrais se prennent sur la page de prix de chaque fournisseur) :

   ```json
   {
       "currency": "EUR",
       "exchange_rates": {"USD": 0.92},
       "roles": {
           "light": {"model": "gemini-flash"},
           "standard": {"model": "gemini-flash", "thinking": "low"},
           "strong": {"model": "claude", "thinking": "high"}
       },
       "models": {
           "gemini-flash": {"platform": "ai.platform.vertexai", "family": "gemini", "region": "eu",
               "prices": [{"since": "2026-12-01", "currency": "USD", "input": 0.33, "cache_read": 0.033, "output": 2.75}]},
           "claude": {"platform": "ai.platform.anthropic", "family": "claude",
               "prices": [{"since": "2026-12-01", "currency": "USD", "input": 3, "cache_read": 0.3, "cache_write": 3.75, "output": 15}]}
       },
       "ceilings": {"daily": 5, "purposes": {"chat": 2}}
   }
   ```

5. Appeler la porte :

   ```php
   $answer = $gateway->ask(AiPurpose::Sorting, $messages, context: new CallContext(account: $userId, subject: 'note:'.$noteId));
   ```

   Tant qu'aucun réglage n'est enregistré, l'appel lève `NoSettings` ; un plafond atteint lève
   `CeilingReached`. Dans les deux cas, l'appel n'est pas parti.

## Les outils

Un outil de l'application est une classe marquée `#[AsTool]` de Symfony AI : le paquet la trouve
seul. Il peut demander un droit, et dire qu'il change quelque chose ou qu'il clôt la réponse :

```php
#[AsTool('delete_note', 'Supprime une note.')]
#[ToolPermission('ROLE_EDITOR')]
final class DeleteNoteTool implements \ArnaudMoncondhuy\Synapse\Agent\Gesture
{
    public static function describe(array $arguments): string
    {
        return 'Supprimer la note '.$arguments['id'].'.';
    }

    public function __invoke(int $id): string { /* … */ }
}
```

L'assistant s'appelle comme la porte, avec en plus ce que le fournisseur peut faire lui-même :

```php
$answer = $assistant->answer(AiPurpose::Chat, $messages, $context, [Capability::WebSearch]);

if (Ending::AwaitingApproval === $answer->ending) {
    // montrer $answer->pending[0]->description, puis :
    $answer = $assistant->resume($answer, [$answer->pending[0]->id() => true]);
}
```

Les outils communs se règlent dans `config/packages/synapse.yaml` : `guides` (le dossier des
fiches), `image_purpose` (l'usage qui dessine, de rôle `image`, avec un service `ImageStore`),
`working_hours` (avec un service `BusyTimes`), `tool_permissions` (le droit d'un outil du paquet).
Le nombre d'allers-retours (`rounds`) et le plafond par réponse (`ceilings.answer`) sont des
réglages en base.

## Les fils de discussion

Un fil appartient à un compte et peut porter sur une fiche. La réponse se donne en direct au
navigateur :

```php
#[Route('/discussion/{id}', methods: ['POST'])]
public function talk(string $id, Request $request, Chat $chat): Response
{
    $thread = $chat->find($id, $this->getUser()?->getUserIdentifier()) ?? throw $this->createNotFoundException();
    $live = $chat->say($thread, $request->getPayload()->getString('message'), 'Tu aides la personne dans son agenda.');

    return LiveAnswer::of($live, static fn (): array => ['conversation' => $thread->id]);
}
```

Le navigateur reçoit `step` (l'étape en cours), `text` (chaque morceau de la réponse), puis `done`
(avec les gestes qui attendent l'accord) ou `error` (une phrase à montrer telle quelle). Les gestes
acceptés ou refusés repartent par `$chat->decide($thread, [$idDuGeste => true])`, qui répond de la
même façon. Un outil peut dire ce qu'il fait pendant qu'il travaille : `#[ToolStep('Je regarde
l\'agenda')]`.

Deux enveloppes se posent sur le client HTTP **propre à la plateforme** (pas sur celui de toute
l'application) : `StalledCallRelauncher` relance un appel resté muet, `PulsingHttpClient` fait battre
le service `Pulse`, que `LiveAnswer::of(..., pulse: $pulse)` transforme en signe de vie pour le
navigateur pendant un long silence.

`summary_purpose` nomme l'usage qui résume les fils trop longs ; sans lui, leur début n'est plus
montré au modèle.

## La fenêtre de discussion

Le paquet livre aussi la fenêtre où l'on parle à l'assistant, bâtie sur le design system. Elle
demande `symfony/twig-bundle`, `symfony/security-csrf`, `symfony/stimulus-bundle` et
`league/commonmark`.

L'application dit qui parle et de quoi, en implémentant `ChatSetup` (le compte, les sujets permis,
l'usage, la consigne, les outils), puis branche ses adresses d'une ligne :

```yaml
# config/packages/synapse.yaml
synapse:
    chat:
        setup: App\Assistant\MyChatSetup
        layout: base.html.twig   # le gabarit que la page entière étend

# config/routes/synapse.yaml
synapse_chat:
    resource: '@SynapseBundle/config/routes/chat.php'
    prefix: /assistant
```

Le sujet est un texte que l'application choisit — « projet:42 », « espace » — : un fil ouvert sur
un sujet ne se montre que là.

**Trois assemblages tout prêts**, faits des mêmes éléments :

- la page entière, à `/assistant/` : la liste des fils à côté du fil ouvert ;
- l'onglet d'une page, qui prend la largeur qu'on lui donne (`--synapse-chat-height` règle sa
  hauteur) ;
- le panneau contre le bord droit, qui reste ouvert d'une page à l'autre. Son bouton flotte contre le
  bord bas ; pour le poser ailleurs — dans la barre du haut —, passer `toggle: false` au panneau et
  inclure `@Synapse/chat/elements/_panel_toggle.html.twig` où l'on veut.

Les trois prennent `note`, une ligne discrète sous la saisie (« L'assistant peut se tromper… »).

La saisie prend les images et les PDF par le trombone, par un collage dans le champ (une capture
d'écran) ou par un dépôt sur la fenêtre ; chaque fichier se retire par sa croix. Ce qui est écrit et
pas encore envoyé se garde dans le navigateur, par conversation, et un message refusé revient dans
la saisie avec ses fichiers. Une image se montre en miniature, dans la saisie comme dans le fil ; le
nom d'un fichier envoyé l'ouvre dans un nouvel onglet, à une adresse que seule la personne à qui est
le fil peut lire.

```twig
{% block stylesheets %}{{ parent() }}<link rel="stylesheet" href="{{ asset('bundles/synapse/chat.css') }}">{% endblock %}

{% set chat = synapse_chat('projet:' ~ project.id) %}
{% if chat %}{{ include('@Synapse/chat/_embedded.html.twig', {chat: chat}) }}{% endif %}
```

**Les éléments**, dans `@Synapse/chat/elements/`, bâtis sur les composants `app-chat` du design system (0.16 au moins), pour composer une autre forme : `_bubble`
(un message), `_step` (ce que fait l'assistant), `_gesture` (un geste qui attend l'accord),
`_error`, `_thread` (le fil, qui place les quatre précédents), `_file` (une pièce jointe d'un
message), `_composer` (la saisie et les pièces jointes), `_list` et `_list_drawer` (les fils), `_head` (le nom du fil, le renommer, le
jeter), `_panel_toggle` et `_panel_head`, `_note`, `_avatar` (la pastille de l'assistant), `_icon` (les icônes de Lucide employées). Un cadre qui les porte reçoit ses attributs de
`@Synapse/chat/_wiring.html.twig`.

Seules les images et les PDF se joignent. La démonstration, sur un faux modèle, se lance par
`demo/bin/start` et s'ouvre sur <http://127.0.0.1:8090>.

## Les commandes

| Commande | Ce qu'elle fait |
|---|---|
| `synapse:settings:import <fichier>` | Enregistre une nouvelle version des réglages (`--author`, `--note`). |
| `synapse:settings:export` | Écrit en JSON les réglages en vigueur ; `--id` pour une version passée, `--history` pour la liste. |
| `synapse:doctor` | Vérifie que les réglages en vigueur suffisent au code d'aujourd'hui. |

Revenir en arrière, c'est exporter une version passée et l'importer de nouveau : l'historique garde
les deux.

## Les règles

Chaque règle de comportement, et le test qui la tient, est dans [docs/decisions.md](docs/decisions.md).

## Vérifier

```bash
./check.sh
```
