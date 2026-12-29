# Synapse

Le tronc commun de l'IA des applications Symfony, bâti sur Symfony AI 1.0.

Une application ne parle jamais à un modèle directement : elle demande à la **porte unique**
(`Gateway`) de faire un appel pour un **usage** (« trier une note », « répondre dans la
discussion »). La porte choisit le modèle, ajoute les protections à la consigne, vérifie les
plafonds, envoie l'appel, puis l'écrit au journal avec son coût — quelle que soit son issue.

## Ce que le paquet fournit

- **La porte unique** : `ask()` pour une réponse entière, `stream()` pour une réponse en direct,
  `embed()` pour les empreintes d'un texte (chercher par le sens), comptées et plafonnées comme le
  reste.
- **Le journal des appels** (`synapse_model_call`) : l'usage, le modèle, la zone, la durée,
  l'issue, les tokens par sorte, le coût dans la monnaie de la facture et dans celle des plafonds,
  le compte et l'objet concernés (des identifiants, jamais des noms ni des contenus).
- **Les limites de dépense par jour**, pour toutes les tâches et par tâche (le plafond, dans les
  réglages), et pour chaque personne (`ceilings.accounts`), comptées avec ce qu'un appel annonce
  pouvoir coûter (`Gateway::ESTIMATE`, `Gateway::estimate()`), et une **réserve** du plafond du jour
  gardée pour certains usages ou étages (`ceilings.reserve`). Voir « Les limites » plus bas.
- **Les gestes comptés** : au plus tant de fois un geste par personne, sur le jour ou sur des heures
  glissantes (`ceilings.gestures`), pour les outils de l'assistant comme pour les gestes qu'une
  application fait sans lui (`GestureQuota`), dans la table `synapse_gesture`.
- **Les limites d'utilisation** : au plus tant de demandes à l'assistant par personne et par heure
  (`ceilings.person_hourly`), au plus tant d'appels d'outils par minute pour un agent MCP au nom
  d'une personne (`ceilings.mcp_per_minute`). Vides par défaut ; un refus n'y compte pas.
- **Les réglages en base** (`synapse_settings_version`) : quel modèle tient chaque rôle, ses prix
  datés, les plafonds, les taux de change. Chaque enregistrement est une version complète, avec son
  auteur ; un réglage qui laisserait un appel sans modèle, sans prix ou sans taux est refusé.
- **Les protections** : un texte ajouté d'office à la fin de chaque consigne (`Safeguards`), le
  repérage des secrets (`SecretMask`), le retrait des informations cachées des photos
  (`ImageMetadata`), et rien de privé dans une recherche sur internet (`PublicText`, avec les
  noms privés que l'application donne par `PrivateNames`). Quatre d'entre elles se coupent dans les
  réglages (« Les protections qui se coupent »).
- **Vertex AI servi par région** (`synapse.vertex`) : chaque modèle est appelé depuis la région
  que ses réglages disent, avec un jeton du compte de service renouvelé avant son terme
  (`Bridge\Google\VertexPlatforms`, `Bridge\Google\GoogleTokenHttpClient`) ; un modèle Gemini
  que Symfony AI ne connaît pas encore se sert quand même, et les modèles ouverts passent par sa
  porte compatible OpenAI.
- **OVH AI Endpoints servi par une clé** (`synapse.ovh`) : ses modèles de texte et l'empreinte
  `bge-m3` se choisissent au catalogue, prix en euros déjà remplis (`Bridge\Ovh\OvhPlatform`).
- **Les clés gardées par l'application** (`ProviderKeys`) : celles d'OVH et de Vertex AI se demandent
  à chaque appel, pour une application qui les range en base et les change à l'écran.
- **La porte sous une boucle d'agent de l'application** (`Agent\GatewayPlatform`) : chaque appel
  nomme son usage et se compte.
- **Les replis, la zone des données et les retraits** : un rôle essaie ses modèles dans l'ordre
  quand le fournisseur ne peut pas servir ; les données restent en Europe sauf autorisation ; un
  modèle retiré n'est plus essayé.
- **L'assistant** (`Agent\Assistant`) : une réponse qui se sert d'outils, bornée en allers-retours
  et en dépense, avec un dernier tour honnête quand elle est arrêtée ; les gestes attendent l'accord
  de la personne.
- **Les outils communs** : fiches de méthode (`read_guide`), question à la personne
  (`ask_person`), signalement de ce qui manque (`report_missing`), créneaux libres
  (`find_free_slots`), création d'image (`generate_image`), recherche sur internet qui ne reçoit
  que ses propres mots (`search_web`), recherche dans la mémoire (`search_memory`), relecture d'une pièce jointe que
  l'historique ne montre plus (`read_attachment`), sous-tâche confiée à un aide (`delegate`,
  voir « Les aides »), question laissée pour plus tard, hors de la discussion (`leave_question`), calcul en Python dans un
  conteneur fermé (`run_code`, voir « Les calculs en Python »), vraie page web lue par un assistant à part
  (`browse_web`, voir « Les pages web lues dans un navigateur ») ; un outil remet un fichier au modèle en
  répondant `Agent\ToolFiles` ; la recherche sur internet et la
  lecture de page se demandent au fournisseur (`Capability`).
- **Les fils de discussion** (`Conversation\Chat`, tables `synapse_conversation`,
  `synapse_conversation_message` et `synapse_conversation_attachment`) : chaque message et chaque
  réponse se gardent, appels d'outils compris ; les pièces jointes se rangent à part, se relisent
  entières pour chaque réponse et ne se lisent pas pour dessiner le fil ; la réponse se donne en direct, avec l'étape en cours ; une réponse qui attend un accord
  survit au rechargement de la page ; les fils longs se résument ; le titre vient du premier
  message, ou d'un modèle quand l'application le règle (`title_purpose`).
- **La réponse en direct au navigateur** (`Bridge\Http\LiveAnswer`), en événements envoyés par le
  serveur, et **la relance d'un appel muet** (`Bridge\Http\StalledCallRelauncher`), à poser sur le
  client HTTP d'une plateforme.
- **Les pages de suivi** (`Bridge\Web\AdminController`) : la vue d'ensemble, le journal des
  appels avec la trace de chacun, les dépenses dans le temps et par partie, le catalogue des outils,
  et les réglages qui se changent à l'écran, avec leurs versions.
- **Les traces** (`CallTraces`, `Gateway\Tracer`) : ce qui est parti vers le modèle et ce qui en
  est revenu, appel par appel, dans une table à part du journal.
- **Le serveur MCP** : les mêmes outils, avec les mêmes droits (`Bridge\Mcp\ToolboxMcpLoader`), quand l'application le demande (`mcp_server: true`).
- **Le serveur OAuth du serveur MCP** (`mcp_oauth`), pour qu'un connecteur — celui de claude.ai —
  agisse au nom d'une personne qui l'a autorisé. Voir « Brancher un connecteur ».
- **Les tâches** (`TaskList`, `Task`, `Trigger`) : l'application déclare ce qui lance chaque appel
  à l'IA, l'onglet « Tâches » le montre, `Testing\TaskCheck` vérifie que c'est vrai, et sa vue
  « Carte » le compare à ce qui a servi, d'après l'origine que le journal garde de chaque appel. Une tâche
  peut avoir plusieurs étages (`StagedPurpose`, `Stage`), chacun à son niveau et avec sa réflexion,
  réglables un par un dans l'onglet « Modèles ». L'assistant
  peut aussi programmer une tâche pour plus tard (`schedule_task`), que `synapse:tasks:run` fait passer.
- **Les consignes modifiables** (`PromptList`, `Prompt`, `Prompts`, table `synapse_prompt_version`) :
  le texte que l'application donne au modèle se change à l'écran, sans toucher au code, avec ses
  variables, ses versions et le retour au texte du code. Voir « Les consignes modifiables ».
- **Les réveils** (`Wake`, `TwoStageWake`) : l'assistant regarde de lui-même pour une personne, aux
  heures ou aux événements que l'application choisit. Un réveil à deux étages trie d'abord à peu de
  frais, ne réfléchit que si cela vaut la peine, puis dit, demande, garde un mot pour plus tard
  (table `synapse_kept_word`) ou se tait, sous des bornes que le paquet tient (la nuit, l'écart entre
  deux regards, les mots du jour, le plafond de la personne, les mains prêtées). Chaque passage
  s'écrit au journal des initiatives (`synapse_initiative`). Voir « Les réveils ».
- **Un pas d'un travail suivi** (`Schedule\WorkStep`) : l'assistant avance un travail confié par la
  personne, en lecture seule, et rend « fait », « pas encore », « j'ai besoin de toi » ou « cela ne
  se fera pas ». L'application garde le travail et sa file. Voir « Un travail suivi, pas à pas ».
- **Ce que l'application appelle elle-même** : le texte d'un PDF tiré sans IA (`FileText`), la
  transcription d'un son (`Agent\Transcriber`), la file des questions laissées à la personne
  (`Agent\QuestionQueue`), le recalcul unique après une rafale (`Bursts`), qui a fixé chaque champ
  (`FieldOrigins`, `Agent\Authorship`) et le suivi des agents du serveur MCP
  (`Bridge\Mcp\AgentWatch`). Voir « Ce que l'application appelle elle-même ».
- **La mémoire à faits** (`Fact`, `Facts`, table `synapse_fact`) : ce que l'assistant sait de la
  personne, chaque fait avec ses preuves, sa certitude et sa fiabilité ; les sortes de preuves
  déclarées par l'application ; un fait qui ne vaut plus se ferme, il ne s'efface pas ; la révision
  bornée d'un verdict du modèle (`Memory\FactRevision`) ; la mémoire simple (`remember`) posée
  dessus. Et **la mémoire où l'on cherche** par les mots et par le sens (`Memory\MemorySearch`,
  outil `search_memory`), en mémoire pour les tests ou dans PostgreSQL avec pgvector, ses empreintes
  calculées par la porte ou par l'application (`MemoryEmbeddings`). Voir « La mémoire à faits ».
- **Les serveurs MCP distants** : ceux que l'application déclare (`mcp_clients`), et ceux que chaque
  personne ajoute pour elle seule, par une clé ou par OAuth (`Bridge\Mcp\ServerConnections`, table
  `synapse_added_server`). Voir « Les serveurs MCP distants ».
- **Des doublures pour les tests** de l'application (`Testing\InMemoryCallLog`,
  `Testing\InMemorySettingsStore`, `Testing\InMemoryMissingReports`, `Testing\InMemoryConversations`,
  `Testing\InMemoryScheduledTasks`, `Testing\InMemoryTaskPasses`, `Testing\InMemoryInitiatives`,
  `Testing\InMemoryKeptWords`, `Testing\InMemoryQuestions`, `Testing\InMemoryBursts`,
  `Testing\InMemoryMcpAgents`, `Testing\InMemoryFacts`, `Testing\InMemoryMemories`,
  `Testing\InMemoryMemoryChunks`, `Testing\InMemoryAddedServers`, `Testing\InMemoryPromptStore`,
  `Testing\ScriptedMemoryEmbeddings` pour des empreintes de la
  mémoire sans réseau, et `Testing\TinyPdf` pour écrire un PDF d'essai),
  et une plateforme qui répond sans appeler personne (`Bridge\Testing\ScriptedPlatform`).

## Brancher le paquet

### Commencer

Le plus petit chemin dans une application Symfony 8.1, avec un faux modèle : ni clé, ni dépense.
`bin/console synapse:doctor` dit à tout moment ce qui manque au branchement, et quoi écrire.

**Une première question.** Le paquet et le design system s'installent depuis GitHub, et le design
system ne démarre pas sans Twig. Dire d'abord où les prendre :

```bash
composer config minimum-stability beta
composer config prefer-stable true
composer config repositories.design-system '{"type":"vcs","url":"https://github.com/arnaudmoncondhuy/design-system","no-api":true}'
composer config repositories.synapse '{"type":"vcs","url":"https://github.com/arnaudmoncondhuy/synapse","no-api":true}'
```

Trois fichiers s'écrivent avant l'installation, car le paquet ne démarre pas sans eux :

```php
<?php
// src/Ai/AiPurpose.php

namespace App\Ai;

use ArnaudMoncondhuy\Synapse\Purpose;
use ArnaudMoncondhuy\Synapse\Role;

enum AiPurpose: string implements Purpose
{
    case Diagnosis = 'diagnosis';
    case Chat = 'chat';

    public function role(): Role
    {
        return match ($this) {
            self::Diagnosis => Role::Light,
            self::Chat => Role::Standard,
        };
    }
}
```

```yaml
# config/packages/synapse.yaml
synapse:
    purposes: App\Ai\AiPurpose
    platforms: ['app.ai.scripted']

services:
    app.ai.scripted:
        class: ArnaudMoncondhuy\Synapse\Bridge\Testing\ScriptedPlatform
        arguments: ['Vérifier la pompe de vidange, puis le filtre.']
```

```php
<?php
// src/Controller/DiagnosisController.php

namespace App\Controller;

use App\Ai\AiPurpose;
use ArnaudMoncondhuy\Synapse\CallContext;
use ArnaudMoncondhuy\Synapse\Gateway\Gateway;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class DiagnosisController
{
    #[Route('/diagnostic')]
    public function __invoke(Gateway $gateway): Response
    {
        $messages = new MessageBag(
            Message::forSystem('Tu aides un réparateur d\'électroménager.'),
            Message::ofUser('Le lave-linge ne vidange plus. Par où commencer ?'),
        );
        $answer = $gateway->ask(AiPurpose::Diagnosis, $messages, context: new CallContext(subject: 'repair:12'));

        return new Response(htmlspecialchars($answer->getContent()));
    }
}
```

Les modèles, leurs prix et les limites de dépense (ici cinq euros par jour, pour toute l'application)
sont des réglages, rangés en base. Les premiers viennent d'un fichier :

```json
{
    "currency": "EUR",
    "ceilings": {"daily": 5},
    "roles": {"light": {"model": "essai"}, "standard": {"model": "essai"}},
    "models": {
        "essai": {
            "platform": "app.ai.scripted", "family": "gemini", "region": "eu",
            "prices": [{"since": "2026-01-01", "currency": "EUR", "input": 1, "output": 2}]
        }
    }
}
```

Une fois ce fichier écrit sous `reglages.json` :

```bash
composer require symfony/orm-pack symfony/twig-bundle arnaudmoncondhuy/synapse
```

Régler alors `DATABASE_URL` dans `.env` (pour un essai sans serveur de base de données :
`sqlite:///%kernel.project_dir%/var/data.db`), puis :

```bash
bin/console doctrine:migrations:diff
bin/console doctrine:migrations:migrate
bin/console synapse:settings:import reglages.json
bin/console synapse:doctor --live
php -S 127.0.0.1:8000 -t public
```

La page `http://127.0.0.1:8000/diagnostic` répond. La migration crée toutes les tables du paquet :
celles des fonctions éteintes restent vides.

**Un vrai modèle.** Il se branche par `ovh`, `vertex` ou `platforms` (étape 2 ci-dessous) et par les
réglages (étape 4) ; le code ne change pas. Avec OVH, il faut un paquet, la clé dans `.env.local`
(`OVH_AI_API_KEY=…`), et deux lignes :

```bash
composer require symfony/ai-generic-platform
```

```yaml
# config/packages/synapse.yaml, sous synapse:
    ovh:
        api_key: '%env(OVH_AI_API_KEY)%'
```

Les réglages, importés comme les premiers, tiennent en ceci, puisque le catalogue du paquet connaît
la famille et les prix du modèle :

```json
{
    "currency": "EUR",
    "ceilings": {"daily": 5},
    "roles": {"light": {"model": "gpt-oss-120b"}, "standard": {"model": "gpt-oss-120b"}},
    "models": {"gpt-oss-120b": {"platform": "synapse.platform.ovh", "region": "eu"}}
}
```

**Les pages de suivi.** AssetMapper s'installe avant StimulusBundle, qui s'appuie sur lui :

```bash
composer require symfony/asset symfony/asset-mapper symfony/translation symfony/security-csrf
composer require symfony/stimulus-bundle
```

```twig
{# templates/base.html.twig #}
{% extends '@DesignSystem/layout.html.twig' %}
{% block brand_label %}Mon application{% endblock %}
{% block javascripts %}{{ importmap('app') }}{% endblock %}
```

```yaml
# config/routes/synapse.yaml
synapse_admin:
    resource: '@SynapseBundle/config/routes/admin.php'
    prefix: /ia
```

Écrire `default_locale: fr` dans `config/packages/translation.yaml`, et retirer de `assets/app.js`
la ligne qui importe `styles/app.css`, dont le fond d'exemple couvrirait celui du design system.

Les pages, à `/ia/`, s'ouvrent au droit `ROLE_ADMIN`, que donne `symfony/security-bundle`. Pour un
essai sur sa propre machine, sans comptes, `role: null` les ouvre à tout le monde ; sous `when@dev`,
il ne suit pas l'application en production :

```yaml
# config/packages/synapse.yaml, à la fin du fichier
when@dev:
    synapse:
        admin:
            role: null
```

**La discussion.** Elle demande `league/commonmark`, et une classe qui dit qui parle et de quoi :

```bash
composer require league/commonmark
```

```php
<?php
// src/Assistant/WorkshopChatSetup.php

namespace App\Assistant;

use App\Ai\AiPurpose;
use ArnaudMoncondhuy\Synapse\ChatSetup;
use ArnaudMoncondhuy\Synapse\Conversation;
use ArnaudMoncondhuy\Synapse\Purpose;

final class WorkshopChatSetup implements ChatSetup
{
    /** Le compte de la personne connectée ; nul dans une application sans comptes, où les fils sont à tous. */
    public function account(): ?string
    {
        return null;
    }

    /** Si la personne peut parler de ce sujet. */
    public function allows(?string $subject): bool
    {
        return true;
    }

    /** L'usage des réponses. */
    public function purpose(?string $subject): Purpose
    {
        return AiPurpose::Chat;
    }

    /** La consigne donnée au modèle. */
    public function instructions(Conversation $conversation): string
    {
        return 'Tu aides le réparateur de l\'atelier.';
    }

    /** Ce que le fournisseur fait lui-même, comme chercher sur internet : ici, rien. */
    public function capabilities(Conversation $conversation): array
    {
        return [];
    }

    /** Les noms des outils permis ; nul pour tous ceux que la personne a le droit d'utiliser. */
    public function tools(Conversation $conversation): ?array
    {
        return null;
    }
}
```

```yaml
# config/packages/synapse.yaml, à ajouter sous synapse
    chat:
        setup: App\Assistant\WorkshopChatSetup
```

```yaml
# config/routes/synapse.yaml, à ajouter
synapse_chat:
    resource: '@SynapseBundle/config/routes/chat.php'
    prefix: /assistant
```

La discussion s'ouvre à `/assistant/`.

### Le branchement en détail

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

   Pour que les écrans nomment chaque usage avec des mots de tous les jours, l'énumération
   implémente `\ArnaudMoncondhuy\Synapse\LabelledPurpose` à la place de `Purpose`, et donne
   `label()` à chacun :

   ```php
   enum AiPurpose: string implements \ArnaudMoncondhuy\Synapse\LabelledPurpose
   {
       // … les cas et role() comme ci-dessus

       public function label(): string
       {
           return match ($this) {
               self::Sorting => 'Trier une note',
               self::Chat => 'Répondre dans la discussion',
           };
       }
   }
   ```

   Les pages de suivi, la page de consommation de chaque personne et `synapse:report` montrent
   alors « Trier une note », la valeur (`sorting`) restant en gris à côté ou en infobulle. C'est
   facultatif : sans `label()`, la valeur s'affiche seule, et un usage du journal que
   l'application ne déclare plus garde toujours sa valeur.

   Les écrans appellent un usage une **tâche**. Une tâche qui demande au modèle de savoir faire
   quelque chose — lire un PDF, écouter un vocal, utiliser les outils — le dit en implémentant
   aussi `\ArnaudMoncondhuy\Synapse\NeedsAbilities`, et en donnant `needs()` à chacune, dans les
   mots du catalogue (`image`, `pdf`, `audio`, `video`, `tools`, `thinking`, `structured`, que
   l'interface donne aussi en constantes) :

   ```php
   enum AiPurpose: string implements \ArnaudMoncondhuy\Synapse\LabelledPurpose, \ArnaudMoncondhuy\Synapse\NeedsAbilities
   {
       // … les cas, role() et label() comme ci-dessus

       public function needs(): array
       {
           return match ($this) {
               self::Sorting => [self::PDF],
               self::Chat => [],
           };
       }
   }
   ```

   La porte garantit alors ces besoins. Quand le modèle de l'appel ne sait pas, d'après le
   catalogue du paquet, elle prend le premier modèle de secours qui sait ; sinon le premier modèle
   des réglages qui sait, produit la même chose (texte, image ou voix), n'est pas retiré et sert
   dans la zone de la tâche, avec la réflexion du modèle qu'il remplace ; sinon l'appel ne part
   pas et lève `NoAbleModel`, sans s'écrire au journal. Le journal écrit le modèle qui a vraiment
   répondu, et le journal de l'application dit le remplacement. Un modèle absent du catalogue, ou
   un modèle de texte dont le catalogue n'écrit pas les compétences, est cru capable ; un modèle
   connu qui parle, dessine ou rend des empreintes, sans compétence écrite, ne l'est pour aucun
   besoin (`KnownModels::mayDo`). Un modèle forcé par
   `CallContext(model: …)` n'est jamais remplacé : s'il ne sait pas, l'appel lève `NoAbleModel`.
   Un besoin qui n'est pas un mot du catalogue empêche l'application de démarrer. C'est
   facultatif : sans `NeedsAbilities`, une tâche ne déclare aucun besoin. Ce que l'appel porte
   (image, PDF, son, vidéo, outils) compte quand même.

   Une tâche qui appelle le modèle en plusieurs **étages** — trier vite puis réfléchir, répondre
   vite puis passer la main au modèle qui a les outils, monter de niveau avec le retard — les
   déclare en implémentant aussi `\ArnaudMoncondhuy\Synapse\StagedPurpose`, et en donnant
   `stages()` à chacune : une liste de `Stage`, chacun avec son nom stable (minuscules, chiffres,
   `-`, `_`, `.`), son niveau (nul : celui de la tâche, réglage propre compris), sa réflexion
   (nulle : celle de son modèle) et son nom lisible :

   ```php
   use ArnaudMoncondhuy\Synapse\{Role, Stage, Thinking};

   public function stages(): array
   {
       return match ($this) {
           self::Chat => [new Stage('quick', label: 'Répondre vite'), new Stage('tools', Role::Standard, label: 'Avec les outils')],
           self::Wake => [new Stage('triage', Role::Light, label: 'Trier'), new Stage('thinking', label: 'Réfléchir')],
           self::NoteCare => [
               new Stage('effort-1', thinking: Thinking::Low, label: 'Premier effort'),
               new Stage('effort-2', Role::Standard, Thinking::Low, 'Deuxième effort'),
               new Stage('effort-3', Role::Strong, Thinking::Medium, 'Troisième effort'),
           ],
           default => [],
       };
   }
   ```

   Un appel nomme son étage dans son contexte, `new CallContext(stage: 'tools')` ou
   `$context->atStage('tools')` ; la porte le sert alors au modèle et avec la réflexion de cet
   étage, et le journal garde l'étage (colonne `stage`). L'application qui veut savoir d'avance
   quel modèle répondra à un étage le demande à la porte, sans rien envoyer :
   `$gateway->routeFor(AiPurpose::Wake, new CallContext(stage: 'triage'))` rend le `ModelRoute`
   (son nom `name`, son nom chez le fournisseur `model`, sa réflexion `thinking`), remplacé comme
   à l'appel quand il ne sait pas faire ce dont la tâche a besoin ; `Settings::routeFor($usage,
   $étage)` et `Settings::levelOf($usage, $étage)` disent ce que les réglages lui donnent avant
   tout remplacement. Les besoins de la tâche valent pour chacun de ses étages. Un appel sans étage
   est servi comme la tâche, et un étage que la tâche ne déclare pas lève
   `\InvalidArgumentException` ; deux étages du même nom empêchent l'application de démarrer.
   C'est facultatif : sans `StagedPurpose`, une tâche n'a qu'un étage et rien ne change.

2. Dire, dans `config/packages/synapse.yaml`, ce qui tient au code. Vertex AI est servi par le
   paquet, depuis la région que les réglages de chaque modèle disent, avec le compte de service de
   l'application (`GOOGLE_APPLICATION_CREDENTIALS`) ; il demande `symfony/ai-vertex-ai-platform` et
   `google/auth`. OVH AI Endpoints est servi par le paquet aussi, avec une clé ; il demande
   `symfony/ai-generic-platform`. Les autres plateformes sont des services de Symfony AI, dont les clés restent dans
   le `.env`.

   ```yaml
   synapse:
       purposes: App\Ai\AiPurpose
       vertex:
           project_id: '%env(VERTEX_AI_PROJECT_ID)%'
       ovh:
           api_key: '%env(OVH_AI_API_KEY)%'
           # http_client: app.ovh_client   # un client de l'application, pour régler ses délais
       platforms: ['ai.platform.anthropic']
   ```

   Une application qui garde ses clés elle-même, chiffrées en base et changées à l'écran, donne
   seulement la clé : un service qui implémente `ArnaudMoncondhuy\Synapse\ProviderKeys`, nommé à la
   place de la valeur. Il est demandé à chaque appel à un modèle, donc un worker sert la nouvelle clé
   sans redémarrer.

   ```yaml
   synapse:
       vertex:
           keys: App\Ai\StoredKeys    # rend le texte JSON du compte de service ; project_id devient facultatif
       ovh:
           keys: App\Ai\StoredKeys    # à la place de api_key
   ```

   ```php
   final readonly class StoredKeys implements ProviderKeys
   {
       public function __construct(private Connection $connection, private KeyVault $vault)
       {
       }

       public function key(string $platform): ?string
       {
           // Relire la base à chaque demande : une valeur gardée en mémoire resterait l'ancienne.
           $closed = $this->connection->fetchOne('SELECT secret FROM provider_key WHERE platform = ?', [$platform]);

           return \is_string($closed) ? $this->vault->open($closed) : null;
       }
   }
   ```

   `$platform` vaut `synapse.platform.ovh` ou `synapse.platform.vertexai`. Le paquet ne garde la clé
   qu'en mémoire, et n'en écrit rien ; le jeton de Google est redemandé dès que le compte de service
   change. Du compte de service, seuls `client_email`, `private_key` (une clé RSA d'au moins 2048
   bits, en texte PEM), `private_key_id` et `project_id` sont lus.

   Le profileur de Symfony, là où il est actif, garde chaque demande HTTP avec ses en-têtes : la clé
   d'OVH et le jeton de Google s'y lisent en clair, quelle que soit la façon de donner la clé. Le
   laisser éteint en production, et prendre une clé à part pour le développement.

   Une clé absente, vide ou inutilisable se lit comme un accès refusé : rien ne part, un modèle
   de secours d'une autre plateforme répond, et sans lui `ModelUnavailable` dit ce qui manque
   (`MissingProviderKey` en est la précédente). `synapse:doctor` échoue quand un modèle choisi attend
   cette clé, et le signale seulement sinon.

   Une clé qui manquait sert dès qu'elle est donnée. Une clé que le fournisseur a refusée compte, elle,
   parmi les échecs du modèle : s'il a été mis de côté (`set_aside`), son secours répond à sa place
   et la clé corrigée ne sert qu'à la fin du délai, ou tout de suite par « Réessayer maintenant » sur
   l'écran des modèles.

   Une application qui appelait déjà Vertex par Symfony AI n'a plus à déclarer ses modèles sous
   `ai.platform.vertexai.model_catalog`, ni sa région dans `ai.platform.vertexai.location` : un
   modèle Gemini se nomme dans les réglages, et sa région aussi. Son bloc `ai.agent` disparaît :
   une réponse qui se sert d'outils passe par `Agent\Assistant`.

3. Créer les tables par une migration de l'application (`doctrine:migrations:diff`), et vérifier
   qu'elle ne crée que les tables `synapse_*`. Une application qui passe d'une version à la
   suivante refait de même : la 0.8 ajoute ainsi la colonne `stage` à `synapse_model_call`, sans
   laquelle un appel qui nomme un étage ne peut pas s'écrire au journal. La 0.9 ne change aucune
   table : le niveau « empreintes » s'écrit `embedding` dans la colonne `role`, qui le contient. La
   0.10 et la 0.11 non plus. La 0.12 ajoute la table `synapse_model_rest`, où la porte compte les
   échecs de suite de chaque modèle. La 0.13 ajoute la table `synapse_gesture`, où se comptent les
   gestes bornés. La 0.14 ajoute la colonne `failure` à `synapse_conversation`, sans laquelle
   aucun fil ne se lit plus. La 0.15 y ajoute la colonne `main` (booléen, nul pour un fil qui
   n'est pas le principal) et la contrainte d'unicité `synapse_conversation_account_main` sur
   `account, main`, sans lesquelles aucun fil ne se lit plus non plus ; le son gardé d'une réponse
   se range dans `synapse_conversation_attachment`, sans colonne nouvelle. Une application qui
   implémente elle-même `Conversations` lui ajoute `main()` et `message()`. La 0.16 ne change aucune
   table. La 0.17 ajoute la colonne `server` (texte de 64, nul pour un appel reçu) à
   `synapse_mcp_call`, sans laquelle le relevé des appels MCP ne se lit plus ; une application qui
   implémente elle-même `McpCalls` ne compte plus que les appels sans serveur dans `countSince()`. La
   0.18 ajoute la table `synapse_tool_choice` (`account` 190, `tool` 128, `consent` 16,
   `chosen_at`), où se rangent les choix des personnes pour les outils ; sans elle, aucune réponse
   qui se sert d'outils ne part. La 0.19 ajoute la table `synapse_held_answer` (`answer_key` 190,
   clé primaire ; `account` 190, nul possible ; `purpose` 64 ; `answer` JSON ; `held_at` et
   `expires_at`, avec l'index `synapse_held_answer_expires_at` sur `expires_at`), où se gardent
   les réponses arrêtées sur des gestes (`Conversation\HeldAnswers`) ; seule une application qui
   s'en sert en a besoin. Pour PostgreSQL, ce que `doctrine:migrations:diff` doit écrire :

   ```sql
   CREATE TABLE synapse_held_answer (account VARCHAR(190) DEFAULT NULL, purpose VARCHAR(64) NOT NULL, answer JSON NOT NULL, held_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, expires_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, answer_key VARCHAR(190) NOT NULL, PRIMARY KEY (answer_key));
   CREATE INDEX synapse_held_answer_expires_at ON synapse_held_answer (expires_at);
   ```

   La 0.20 ajoute à `synapse_conversation_message` trois colonnes, toutes nul possible — `text`
   (le texte à plat, où l'on cherche), `data` (JSON, les données que l'application joint, sorties
   du contenu) et `data_keys` (le nom de leurs clés) — et l'index
   `synapse_conversation_message_created_at` sur `created_at` ; sans elles, aucun message ne se lit
   plus. Pour PostgreSQL :

   ```sql
   ALTER TABLE synapse_conversation_message ADD text TEXT DEFAULT NULL;
   ALTER TABLE synapse_conversation_message ADD data JSON DEFAULT NULL;
   ALTER TABLE synapse_conversation_message ADD data_keys TEXT DEFAULT NULL;
   CREATE INDEX synapse_conversation_message_created_at ON synapse_conversation_message (created_at);
   ```

   Les messages déjà gardés se relisent comme avant, mais la recherche dans les fils
   (`findMessages`) ne les voit qu'une fois repris : lancer une fois, après la migration,
   `bin/console synapse:conversations:reindex` (sans danger relancée, ou pendant que l'application
   tourne). Une application qui implémente elle-même `Conversations` lui ajoute `findMessages()` et
   `replaceData()`.

   La 0.21 ajoute à `synapse_initiative` sept colonnes, toutes nul possible — `moment` (64),
   `worth` et `urgent` (booléens), `triage` (500), `gesture` (16), `seen` (64) et `made` (JSON) —,
   sans lesquelles aucun passage ne se lit plus ; et la table `synapse_kept_word`, où se gardent
   les mots des réveils à deux étages, dont seule une application qui en déclare un a besoin. Pour
   PostgreSQL :

   ```sql
   ALTER TABLE synapse_initiative ADD moment VARCHAR(64) DEFAULT NULL;
   ALTER TABLE synapse_initiative ADD worth BOOLEAN DEFAULT NULL;
   ALTER TABLE synapse_initiative ADD triage VARCHAR(500) DEFAULT NULL;
   ALTER TABLE synapse_initiative ADD urgent BOOLEAN DEFAULT NULL;
   ALTER TABLE synapse_initiative ADD gesture VARCHAR(16) DEFAULT NULL;
   ALTER TABLE synapse_initiative ADD seen VARCHAR(64) DEFAULT NULL;
   ALTER TABLE synapse_initiative ADD made JSON DEFAULT NULL;
   CREATE TABLE synapse_kept_word (wake VARCHAR(64) NOT NULL, account VARCHAR(190) NOT NULL, initiative UUID NOT NULL, text TEXT NOT NULL, kept_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, ring_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, leaving VARCHAR(190) DEFAULT NULL, about VARCHAR(190) DEFAULT NULL, until_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, rung_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, fell_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, fell VARCHAR(500) DEFAULT NULL, id UUID NOT NULL, PRIMARY KEY (id));
   CREATE INDEX synapse_kept_word_account_kept_at ON synapse_kept_word (account, kept_at);
   CREATE INDEX synapse_kept_word_waiting ON synapse_kept_word (rung_at, fell_at, ring_at);
   ```

   Une application qui implémente elle-même `Initiatives` lui ajoute `since()`, `lastLooked()` et
   `lastSeen()`.

   La 0.22 ajoute trois tables, dont seule une application qui s'en sert a besoin :
   `synapse_question` (les questions laissées aux personnes), `synapse_burst` (les rafales en
   cours) et `synapse_mcp_agent_address` (les adresses des agents du serveur MCP). Pour
   PostgreSQL :

   ```sql
   CREATE TABLE synapse_question (account VARCHAR(190) NOT NULL, text TEXT NOT NULL, asked_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, choices JSON NOT NULL, subject VARCHAR(190) DEFAULT NULL, reason VARCHAR(300) DEFAULT NULL, later_until TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, answer TEXT DEFAULT NULL, closed_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, closed_as VARCHAR(16) DEFAULT NULL, closed_why VARCHAR(300) DEFAULT NULL, id UUID NOT NULL, PRIMARY KEY (id));
   CREATE INDEX synapse_question_account_closed_at ON synapse_question (account, closed_at);
   CREATE INDEX synapse_question_account_asked_at ON synapse_question (account, asked_at);
   CREATE TABLE synapse_burst (ticket VARCHAR(64) NOT NULL, started_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, requested_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, burst_key VARCHAR(190) NOT NULL, PRIMARY KEY (burst_key));
   CREATE TABLE synapse_mcp_agent_address (account VARCHAR(190) DEFAULT NULL, first_seen_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, last_seen_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, agent VARCHAR(190) NOT NULL, address VARCHAR(64) NOT NULL, PRIMARY KEY (agent, address));
   CREATE INDEX synapse_mcp_agent_address_last_seen_at ON synapse_mcp_agent_address (last_seen_at);
   ```

   Une application qui implémente elle-même `Conversations` lui ajoute `findConversations()`.

   La 0.23 ajoute la table `synapse_fact`, où se rangent les faits et désormais les notes de la
   mémoire simple ; sans elle, ni `remember` ni la page « Mémoire » ne marchent. Pour PostgreSQL
   (vérifié sur PostgreSQL 18) :

   ```sql
   CREATE TABLE synapse_fact (scope VARCHAR(16) NOT NULL, account VARCHAR(190) DEFAULT NULL, subject VARCHAR(190) DEFAULT NULL, statement TEXT NOT NULL, reasoning TEXT NOT NULL, certainty VARCHAR(16) NOT NULL, evidence JSON NOT NULL, origin VARCHAR(16) NOT NULL, status VARCHAR(16) NOT NULL, author VARCHAR(190) DEFAULT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, topic VARCHAR(64) DEFAULT NULL, closed_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, closed_why VARCHAR(500) DEFAULT NULL, replaced_by UUID DEFAULT NULL, replaces JSON NOT NULL, held_by VARCHAR(190) DEFAULT NULL, id UUID NOT NULL, PRIMARY KEY (id));
   CREATE INDEX synapse_fact_account ON synapse_fact (account);
   CREATE INDEX synapse_fact_subject ON synapse_fact (subject);
   CREATE INDEX synapse_fact_author ON synapse_fact (author);
   ```

   Les notes de l'ancienne table `synapse_memory` se reprennent ensuite, une fois, par
   `bin/console synapse:memories:to-facts` (sous leurs identifiants ; sans danger relancée). La
   table `synapse_memory` reste décrite à Doctrine, pour qu'aucune migration ne l'efface avant la
   reprise ; elle ne sert plus. Une application qui implémente elle-même `Memories` n'a rien à
   changer : `Memory` porte deux champs de plus, facultatifs (`certainty`, `reliability`). Un
   identifiant de note doit désormais être un UUID (`remember` et la page « Mémoire » en donnent
   déjà un). La table des morceaux où l'on cherche, elle, n'est pas décrite à Doctrine : voir « La
   mémoire à faits ».

   La 0.23.1 ne change aucune table : un nom privé (`PrivateNames`) s'y reconnaît sans tenir
   compte des accents ni de la casse, et « Helene » ne part plus vers un moteur de recherche quand
   l'application a donné « Hélène ».

   La 0.24 ne change aucune table. Les empreintes de la mémoire passent par une porte remplaçable,
   `MemoryEmbeddings` (voir « Chercher dans la mémoire ») : une application qui construit elle-même
   `Memory\MemoryIndex` ou `Memory\MemorySearch` leur donne un `MemoryEmbeddings` (par exemple
   `new Memory\GatewayMemoryEmbeddings($gateway, $usage, 3072, $ceilings)`) à la place de la porte et
   de l'usage ; celle qui les prend du conteneur n'a rien à changer. Le rangement s'arrête
   désormais avant le dernier dixième des plafonds du jour de l'usage des empreintes, gardé aux
   recherches (`synapse.memory.search_share`).

   La 0.25 ne change aucune table, et sans réglage la discussion fait ce qu'elle faisait. S'y
   ajoutent les réglages `synapse.chat.files`, `synapse.chat.while_answering` et
   `synapse.chat.api.speak`, ce qu'il faut à une application qui répond elle-même
   (`Chat::working()`, `answered()`, `stopRequested()`), et l'effacement d'un fil par l'API, dont
   la révision reste 1. Une application qui implémente elle-même `Conversations` lui ajoute deux
   méthodes, `locked()` et `annotate()`, et lit `ConversationQuery::$words` et `$offset` ; celle qui
   construit elle-même `Bridge\Web\ChatController` lui donne un `Conversation\ChatFiles` à la place
   du `FileReading`. Le fil se relit désormais à chaque écriture d'une réponse : un nom, une
   corbeille ou un arrêt donnés pendant qu'elle se fait ne sont plus écrasés par elle.

   La 0.25.1 ne change aucune table. Claude Opus 5.6 et Sonnet 5.6 entrent au catalogue, et la
   plateforme `ai.platform.anthropic` du bundle de Symfony AI s'ouvre d'elle-même aux modèles Claude
   que son catalogue ne connaît pas encore ; une application qui construit sa plateforme par
   `Factory::createPlatform()` lui donne un `Bridge\Anthropic\ClaudeCatalog`. Sur Google Cloud, ces
   deux modèles ne se servent pas depuis une région seule. Avec une forme imposée, une réponse de
   Claude coupée par son plafond ou refusée lève désormais `UnfinishedAnswer` au lieu d'être rendue
   telle quelle. Un appel muet se relance après 45 secondes au lieu de 20. Les modèles Claude ajoutés
   depuis le catalogue portent le prix de ce qui s'écrit au cache ; ceux qui sont déjà dans les
   réglages gardent le leur, à vérifier (`cache_write` : 1,25 fois l'entrée).

   La 0.26 ne change aucune table, et la révision de l'API reste 1. `GET /fils/<id>` et
   `GET /fils/principal` prennent `last`, le nombre de derniers messages voulus, et leur réponse dit
   par `earlier` s'il y en a d'autres avant. Une application qui implémente elle-même
   `Conversations` n'a rien à changer ; si elle implémente aussi `RecentMessages`, la fin d'un fil se
   lit sans le reste.

   La 0.26.1 ne change aucune table : sous PostgreSQL, une recherche de fils avec `mainFirst` rend
   bien le fil principal en premier ; il venait en dernier.

   La 0.27 ne change aucune table. Une réflexion de réveil s'estime d'après les précédentes, et
   `WakeRules::$stepOutput` dit ce qu'un appel écrit d'ordinaire ; `TwoStageWaker::wake()`, `ring()`
   et `left()` prennent un moment (`now`). Le journal des appels s'additionne par réponse
   (`CallGrouping::Run`) et se cherche par étage (`CallQuery::$stage`) : une application qui
   implémente elle-même `CallLog` les honore, et celle qui construit elle-même `TwoStageWaker` lui
   donne ce journal en dernier (`log`), sans quoi une réflexion s'estime toujours au pire.

   La 0.27.1 ne change aucune table : un mot gardé qui donne à la fois une heure (`at`) et un départ
   (`leaving`) est retenu, avec sa raison ; l'heure l'emportait sans le dire.

   La 0.28 ne change aucune table. Les gestes comptés par le paquet se lisent en français sur la page
   « Limites », et `synapse.gesture_names` les renomme. L'onglet « Actions » montre les outils que
   l'application ne sert qu'à son serveur MCP, quand leur boîte porte l'étiquette
   `synapse.mcp_toolbox`. `Schedule\Upcoming` rend ce qui est prévu pour une personne, et
   `PlannedSource` y ajoute ce que l'application prévoit.

   La 0.29 ajoute la table `synapse_added_server` (`doctrine:migrations:diff` la crée), vide et sans
   effet tant que `synapse.added_servers` n'est pas activé : les serveurs MCP que chaque personne
   ajoute pour elle. Une application qui a son propre `ToolAccess` y laisse passer les outils dont le
   nom commence par `own_`.

   La 0.30 ne change aucune table. `Schedule\WorkStep` fait un pas d'un travail que l'application
   suit elle-même, et `ScriptedPlatform` sait faire appeler un outil au modèle.

   La 0.31 ne change aucune table. Un pas d'un travail suivi et une tâche posée par l'assistant
   reçoivent l'outil `search_web` quand l'application l'offre ; ils ne le voyaient pas. Une
   application qui l'offre déjà verra donc ces travaux chercher, et ces recherches se paient sous les
   mêmes plafonds. Une application qui a son propre `ToolAccess` le permet aussi à une personne
   absente (`LendsRights::allowsFor()`).

   La 0.31.1 ne change aucune table : le premier tri d'un réveil à deux étages dit pourquoi (`why`)
   avant de conclure (`worth`). Il concluait d'abord, et disait trop souvent oui : un réveil devrait
   donc réfléchir moins souvent pour rien.

   La 0.32 change une colonne : `about`, de `synapse_kept_word`, garde une liste au lieu d'une seule
   chaîne. Pour PostgreSQL, à écrire telle quelle dans la migration, Doctrine ne sachant pas
   convertir les lignes déjà là :

   ```sql
   ALTER TABLE synapse_kept_word ALTER about DROP DEFAULT, ALTER about TYPE JSON USING CASE WHEN about IS NULL THEN NULL ELSE json_build_array(about) END;
   ```

   Chaque parole d'un réveil à deux étages nomme maintenant ce dont elle parle : `WakeWord::$about`
   le donne pour un mot dit ou une question, et `KeptWord::$about` passe de `?string` à une liste, que
   lisent `KeepsWords::falls()`, `KeepsWords::ring()` et une application qui implémente elle-même
   `KeptWords`. `KeepsWords::about()` reste demandé par chose, mais reçoit aussi une étiquette de
   quelques mots quand la réflexion ne connaît pas d'identifiant : une application qui refuse tout ce
   qu'elle ne connaît pas retient ces mots-là.

   La 0.32.1 ne change aucune table : une date (« 2026-12-30 », « 30.12.2026 ») ou une période de
   deux années (« 2026-2027 ») n'est plus prise pour un numéro par `PublicText::asksToContact()` et
   `PublicText::disguisedContact()`. Un mot de l'assistant ou un résumé de recherche qui en porte une
   n'est donc plus retenu pour cela.

   La 0.33 ne change aucune table. Un passage rapide sans `quick_tools` reçoit les définitions des
   outils de la réponse, et les échanges d'outils du fil, au lieu d'une liste de noms : il passe la
   main en appelant un outil, qui ne s'exécute pas, et n'annonce plus un geste que personne ne fait.
   Son appel porte donc plus de texte, et coûte un peu plus. Le modèle du rôle rapide doit savoir se
   servir d'outils : quand son fournisseur refuse l'appel, c'est celui de l'usage qui répond.

   La 0.33.1 ne change aucune table : une application peut prendre la 0.20 du design system, et la
   0.19 reste acceptée.

   La 0.34 ne change aucune table. `TwoStageWaker` ne reçoit plus les réglages : une application
   qui le construit elle-même retire son troisième argument. Un réveil à deux étages n'a plus de
   réserve pour l'urgent : le
   premier tri ne répond plus `urgent`, `ceilings.urgent` reste accepté mais aucun réveil ne le lit,
   et la colonne `urgent` des initiatives reste nulle pour les nouveaux passages. Un même résumé
   repart au modèle à chaque regard : `WakeMoment` perd `again`, et son troisième argument est
   maintenant `early` — une application qui l'écrivait par sa position (`new WakeMoment('nom',
   'raison', true)`) le nomme, ou le retire. `WakeRules::$gap`, `$words` et `$waiting` acceptent
   nul (pas d'écart, pas de borne) ; leurs valeurs de départ ne changent pas. `WakeWord` gagne
   `ring` : l'application qui remet un mot dit ne fait sonner le téléphone que s'il est vrai. Un mot
   se garde aussi pour un autre jour : `day()` est alors demandé pour l'heure où il sonnerait, et
   doit répondre pour ce moment-là — sa journée de ce jour-là, et `night` si l'heure tombe dans sa
   nuit —, pas pour maintenant. `Gateway::CACHED` dit si le début d'un appel à Claude se relira
   (voir « Garder le début d'un appel »). L'essai des modèles des réglages passe par `ModelProbe` :
   une application qui ne déclare rien garde l'essai par la porte, rien à changer (voir « L'essai
   des modèles »).

   La 0.35 ne change aucune table. Un mot ou une question que `TwoStageWake::deliver()` retient
   revient à la réflexion, avec la raison rendue, et elle décide une seconde fois, une seule :
   `deliver()` peut donc être appelé deux fois dans un même passage, pour un autre mot, sous la
   même initiative (`$initiative->id`). Un refus doit rester sans effet de bord : rien d'écrit,
   rien qui sonne, rien de compté avant de rendre sa raison. Cette raison part au modèle telle
   quelle : elle s'écrit pour lui, sans rien qui ne doive pas sortir. Quand la seconde décision
   aboutit, la raison du passage commence par « un premier mot retenu (…) »
   (`TwoStageWaker::FIRST_HELD`) ; retenu deux fois, le passage s'inscrit « Retenu » avec les deux
   raisons, la première d'abord (voir « Les réveils à deux étages »).

   La 0.36 ajoute à `synapse_model_call` les colonnes `origin` (texte de 190), `origin_case` (texte
   de 64), `origin_parent` (texte de 190), `tools_offered` et `tools_called` (JSON), toutes nulles
   pour un appel qui n'en a pas : sans elles, aucun appel ne s'écrit plus au journal, puisque la
   porte nomme désormais la commande ou la page de chacun. Une application qui construit elle-même
   `Gateway` ou `GatewayMemoryEmbeddings` leur passe `Origins` pour que l'origine s'écrive ; sans,
   rien ne change. Pour que les messages se nomment, elle ajoute `Bridge\Messenger\OriginMiddleware`
   à son bus (voir « La carte »). `Trigger::event()` prend un troisième argument, le cas.

   La 0.37 ajoute à `synapse_model_call` la colonne `brief` (JSON, nulle pour un appel qui ne
   donne rien à lire, comme une empreinte) : sans elle, aucun appel ne s'écrit plus au journal.
   Rien d'autre ne change pour une application qui ne nomme rien : ses appels gardent alors ce
   que Synapse nomme lui-même (ses consignes, ce qu'un outil a rendu, les réponses d'avant), et le
   reste compte comme non décrit. Pour que la carte dise ce que lit chaque tâche, elle nomme les
   morceaux de ses consignes avec `Brief::part()` (voir « Ce que lit chaque appel »). Une
   application qui construit elle-même `Gateway` lui passe `Brief`.

   La 0.38 ne change pas les tables. Une tâche peut dire ce qu'elle écrit (`writes:`, en quelques
   mots par chose) et ce que son passage envoie à la suite (`launches:`, le nom des messages tel
   que le journal les garde comme origine) ; la carte compare ces suites à ce que le journal voit,
   et dessine la frise de la période (voir « Ce que chaque tâche écrit et enchaîne »).

   La 0.38.1 ne change pas les tables. Le journal garde sous un nom fixe les outils d'un serveur
   qu'une personne a ajouté (« un outil d'un serveur ajouté ») et un outil que le modèle demande
   sans qu'on le lui ait offert (« un outil inconnu ») : le premier porterait le nom qu'elle a
   donné à son serveur, le second ce que le modèle a recopié. Les appels déjà au journal ne
   changent pas.

   La 0.39 ne change pas les tables. La carte connaît ce que Synapse lance lui-même (ses pages, ses
   commandes, sa recherche dans la mémoire) et n'en fait plus des écarts ; une application qui les
   déclarait n'a rien à retirer, sa phrase l'emporte (voir « La carte »).

   La 0.40 ne change pas les tables, ni aucun nom du code, réglage ou adresse. Trois mots se
   partagent les écrans : l'IA fait une **tâche** (un travail, avec son modèle et son coût), se sert
   d'**outils** (ce que l'assistant peut prendre en main), dans les limites des **options** (ce qui
   s'active ou se coupe). « Outils » remplace « Actions » et « Options » remplace « Fonctions » ; ce
   que l'assistant fera plus tard se lit sous « Programmé pour plus tard », et son outil s'appelle
   « Programmer pour plus tard ». Une application qui a son propre lien « Mes fonctions » vers
   `synapse_chat_features`, ou un test qui lit ces mots, les change chez elle. Changent aussi, hors
   des écrans : le titre d'une conversation neuve ouverte par ce qui était programmé
   (« Programmé : … » au lieu de « Tâche : … » ; les anciennes gardent le leur), le refus du serveur
   MCP quand un outil est coupé (« Cette option est coupée… »), le message de
   `synapse:declaration:check` sur un outil inconnu, le nom du besoin « utilise les outils » dans les
   messages sur un modèle qui ne sait pas, et les libellés de `ScheduledTaskState` (« Fait »,
   « Arrêté » ; les valeurs rangées dans la table sont les mêmes).

   La 0.40.1 ne change pas les tables. Sur la carte, une tâche de l'application qui part d'une page ou
   d'une commande de Synapse sans le déclarer redevient un écart (la 0.39 n'en disait plus rien), sauf
   la tâche qui déclare répondre dans la discussion et ce que Synapse appelle de lui-même : des écarts
   peuvent donc paraître, à déclarer une fois (voir « La carte »). Les cas qu'une application marque sur
   une page de Synapse paraissent un par un, sauf si elle déclare cette page sans cas ; et une réponse
   compte pour la tâche qui répond, même quand un réveil du même usage est déclaré avant elle. Ce que l'assistant avait programmé
   commence son message par « Programmé : … » au lieu de « Tâche « … » » ; son échec s'écrit au journal
   technique « Ce que l'assistant avait programmé a échoué. », et deux raisons d'échec changent de mots
   au journal des initiatives.

   La 0.40.2 ne change ni les tables, ni aucun nom du code ou réglage. L'assistant dit « C'est
   programmé » au lieu de « C'est posé » : la description de l'outil `schedule_task`, ce qu'il rend et
   la consigne de ce qui passe à l'heure dite changent de mots, pas de règles. Un test ou une consigne
   d'application qui cite « C'est posé » ou « Rien n'a été posé » les change chez elle ; une consigne qui
   dit que `schedule_task` « pose une tâche » gagne à dire « programme », sinon l'assistant entend les
   deux mots.

   La 0.41 ne change pas les tables, ni aucun réglage, adresse ou nom de route. Les pages de suivi
   passent de dix onglets à sept, en deux groupes : « Suivi » (Aperçu, Tâches, Dépenses, Appels) et
   « Réglages » (Modèles, Outils et options, Limites). La carte devient une vue de « Tâches », le
   catalogue une vue de « Modèles », et les outils échangés avec les services reliés une vue
   d'« Appels » ; « Outils » et « Options » ne font qu'une page, que `/outils` et
   `/reglages/fonctions` montrent toutes les deux. Chaque information n'a plus qu'une place : le
   tableau des tâches quitte l'aperçu, et leurs fiches quittent la carte. Deux tâches qui partagent
   un usage ont désormais chacune leurs chiffres, au lieu du total de l'usage sur les deux. La carte
   montre sept jours par défaut au lieu de trois, comptés entiers comme dans les dépenses. Les
   onglets que l'application ajoute (`admin.tabs`) se rangent dans leur propre groupe, sans rien
   changer chez elle. Un test d'application qui lit le nom d'un onglet, le tableau des tâches sur
   l'aperçu ou une fiche de tâche sur la carte les cherche à leur nouvelle place ; un gabarit qui
   remplaçait `admin/tools.html.twig` n'a plus d'effet (la ligne d'un outil est
   `admin/_tool_row.html.twig`). La phrase d'introduction de l'aperçu change : une application qui la
   recopie la met à jour. Un gabarit d'application qui passe `synapse_tab` écrit `models` au lieu de
   `settings` ou `catalog`, `tools` au lieu de `features`, et `tasks` au lieu de `map`. Qui appelle
   ces classes à la main : `AdminScreen::overview()` ne rend plus `purposes` ni `others`,
   `AdminScreen::placements()` n'existe plus, et le constructeur de `TasksScreen` change. La liste des
   tâches compte au plus les 10 000 derniers appels de la durée choisie, et le dit. Les messages
   d'erreur qui citaient l'onglet « Préréglages » citent « Modèles ».

   La même version change ce qui peut partir dans une recherche sur internet
   (`PublicText::allows()`). Une période de deux années (« calendrier scolaire 2026-2027 ») passe
   désormais, sauf quand d'autres chiffres la touchent ou que la seconde année ne suit pas la
   première ; une date complète reste refusée. Sont refusés en plus : un téléphone écrit avec des
   signes inhabituels entre ses chiffres (« 06 - 12 - 34 - 56 - 78 », « 06,12,34,56,78 »), et un texte
   que le filtre ne peut pas lire (mal encodé, ou une suite de chiffres démesurée). Un tel texte est
   aussi écarté par `PublicText::asksToContact()` et `disguisedContact()`.

   La 0.42 ne change ni les tables, ni aucun réglage. Trois corrections de sécurité : prendre cette
   version sans attendre. Le texte d'une réponse qui s'écrit dans la fenêtre de discussion ne peut plus
   poser de balise dans la page. Et un fichier joint ou cité dans le message de la personne, ou montré
   au modèle par un outil (`ToolFiles`), compte comme un texte venu du dehors : la réponse qui le lit
   demande l'accord avant tout outil qui n'est pas déclaré en lecture seule, même réglé « Toujours
   autoriser ». Un vocal reste la parole de la personne. Un outil d'application qui ne fait que lire se
   déclare en lecture seule (`readOnlyHint: true`), sinon il demande l'accord après une photo ou un
   document. Une application qui écrit elle-même le texte d'un fichier dans le message l'encadre avec
   `Fence` ou `OutsideText`, sans quoi rien ne le distingue de la parole de la personne. Enfin, la note
   de sujet qu'un autre compte a retenue n'est plus prise pour acquise : elle part à part, marquée à
   vérifier, et la réponse qui la lit demande l'accord de la même façon. Une note de sujet sans auteur
   est traitée comme celle d'un autre.

   La même version ferme des sorties de données privées. Une image montrée au modèle par un outil part
   sans ses informations cachées ; dans un format qui ne se nettoie pas (HEIC, GIF), elle ne part plus
   et le modèle le lit. Un nom privé se reconnaît dans une recherche sur internet quel que soit
   l'accent retiré (« Łukasz », « Lukasz ») ou le signe invisible qui le touche. La révision de la
   mémoire ne réunit plus une note privée et une note de sujet. Une région de modèle qui n'a pas la
   forme d'une région (« eu », « global », « europe-west4 ») est refusée à l'enregistrement et à l'appel.

   Elle resserre enfin les limites. Une action bornée par `ceilings.gestures` l'est aussi quand un agent
   la demande par le serveur MCP, sur le même compte. Dès qu'un plafond s'applique, une personne a au
   plus dix appels en route à la fois, tenus dans `cache.app` : le suivant lève `CeilingReached`, avec
   `hourly` à vrai (réessayer bientôt). Une application qui lance plus de dix appels en parallèle pour
   un même compte les étale, ou les fait sans compte ; plusieurs serveurs qui ne partagent pas ce cache
   comptent chacun de leur côté. Une réponse arrêtée en route se paie dans les plafonds au moins pour le
   texte envoyé et reçu. Un serveur MCP a vingt secondes pour donner ses outils, et ceux d'une personne
   trente ensemble. Le nom d'un fichier part au modèle sur une seule ligne, cent caractères au plus ; une
   action dont le texte porte des caractères invisibles est refusée ; et une réponse qui peut faire lire
   une page web au fournisseur (`Capability::PageReading`) demande l'accord avant de changer quoi que ce
   soit.

   Enfin, `bin/console synapse:traces:purge` efface les traces passées de leur durée de garde, sans
   attendre un autre appel (`--all` les efface toutes) : à lancer une fois dans une application qui a
   coupé ses traces. L'identifiant de source d'un `MemoryChunk` ne porte plus de « | » : il est refusé.
   `SecretMask` masque aussi le jeton d'une adresse (`?token=`, `?key=`, `?code=`…, seize signes ou plus),
   que l'assistant ne peut donc plus redonner. Un outil distant du même nom qu'un outil de l'application
   est écarté. Un fichier joint se redemande au serveur à chaque affichage. `SecretMask` masque
   aussi ce qui suit « Bearer », un jeton signé et une clé d'hébergeur (`AKIA…`).

   Quatre changements se voient à l'écran ou dans les réponses. Le résumé d'un fil long ne recopie plus
   un texte venu du dehors, lu par un outil ou encadré dans un message. Une image de plus de quarante
   millions de points n'a plus de vignette : la bulle montre l'original. Une trace plus vieille que
   `traces.keep_days` ne se montre plus dans les pages de suivi. Un bouton de réponse proposé qui porte
   des lettres invisibles disparaît, et une note les perd.

   La 0.43 ne change aucune table. Un plafond par personne et par mois existe
   (`ceilings.accounts.monthly`), réglable sur la page « Limites », qui dit aussi, avec ou sans ce
   plafond, qui a dépensé quoi dans le mois (les vingt premiers) ; chaque personne en voit sa part sur « Ma consommation », comme celle de son
   plafond du jour quand elle en a un. Un plafond de dépense de plus
   d'un milliard est refusé, à l'enregistrement. Rien à faire : sans la nouvelle clé, aucun appel n'est
   refusé de plus.

   Le code d'une application lit aussi un outil d'un serveur de `mcp_clients` sans passer par un modèle
   (`Bridge\Mcp\RemoteTools::read()`), en lecture seule et avec les gardes de l'assistant ; et
   `Testing\TrialSettings` joue un essai que les plafonds n'arrêtent pas, en `dev` et en `test` seulement, quand
   l'application le déclare. Rien à faire pour qui ne s'en sert pas.

   « Commencer », en tête de « Brancher le paquet », mène d'une application vide à une première
   question, aux pages de suivi, puis à la discussion. `synapse:doctor` dit aussi ce qui manque au
   branchement : une table absente, une route importée sans ce qu'elle demande, un droit sans la sécurité
   de Symfony. Il échoue alors : un déploiement qui le lance peut s'arrêter là où il passait. Une
   table que rien de branché ne lit se dit « à savoir », sans échec. Les pages de suivi disent quel paquet
   ou quelle ligne leur manque ; `AdminController::UNWIRED` n'existe plus.

   La 0.44 ne change aucune table. OVH AI Endpoints se branche par une clé (`synapse.ovh.api_key`, avec
   `symfony/ai-generic-platform`) : ses modèles de texte et l'empreinte `bge-m3` se choisissent alors au
   catalogue, à leurs prix en euros. Rien à faire pour qui ne s'en sert pas.

   Une application qui servait déjà OVH par une plateforme à elle peut la garder, ou la retirer : ses
   modèles nomment alors `synapse.platform.ovh` dans les réglages, avec la famille `openai` et la région
   `eu`. Dans les deux cas, le catalogue connaît désormais ces modèles : une tâche qui a un besoin (lire un
   PDF, une image) saute celui qui ne sait pas le remplir, là où il était cru capable. Le catalogue écrit
   la monnaie de chaque prix à côté de lui.

   Le catalogue fait foi sur ce que sait faire un modèle, même quand la tâche n'a rien déclaré : une image,
   un PDF, un son, une vidéo ou des outils ne partent plus vers un modèle qu'il dit incapable de les
   prendre. Le premier modèle des réglages qui sait répond à sa place, dans la zone de données de la
   tâche ; son prix peut différer. Sans aucun, l'appel lève
   `NoAbleModel` avant de partir, et la discussion dit ce qui manque. Si les fichiers sont tous
   joints à des messages d'avant, l'appel part quand même, une phrase à leur place. Un modèle se
   reconnaît à son nom, quelle que soit la plateforme qui le sert ; absent du catalogue, il est cru capable,
   comme avant. Si un fournisseur refuse malgré tout une demande qui porte un fichier ou des
   outils, le modèle de secours suivant est essayé, puis la demande repart une fois sans ses fichiers, ce
   que le modèle lit.

   Une image qui ne se nettoie pas de ses informations cachées n'arrête plus l'appel. Un GIF est refait en
   PNG avant de partir (sa première vue seulement). Sans l'extension GD, au-delà de quatre millions de points,
   ou quand le serveur ne sait pas l'ouvrir (HEIC, JPEG abîmé), l'image part et se garde telle quelle, avec la
   position qu'elle porte peut-être ; cela vaut aussi pour l'image que rend un outil. Si cette position ne doit
   pas sortir, convertir la photo avant. `UncleanableImage` et `LiveAnswer::UNREADABLE_IMAGE` n'existent plus : retirer le code qui les
   nommait.

   La 0.45 ne change aucune table. Dans les réglages, `family` et `prices` peuvent s'omettre pour un
   modèle du catalogue : ils s'écrivent dans la version au moment de l'enregistrement. Rien à faire :
   ce qui est déjà écrit reste tel quel et l'emporte toujours. Quand le prix du catalogue n'est pas
   sûr (une autre région, par exemple), l'enregistrement est refusé comme avant, et dit quoi écrire
   (voir « Les prix », étape 4).

   Un modèle Claude ou Gemini pris au catalogue, d'un interrupteur ou ainsi, porte désormais le prix des
   recherches sur internet (10 et 14 USD les mille), qui s'y comptaient à zéro. Ceux qui sont
   déjà dans les réglages gardent le leur : si leurs réponses cherchent sur internet, vérifier que
   `search` y est écrit.

   Là où un worker répond (`synapse.answer_queue`), la personne voit
   le texte arriver, comme quand la page répond elle-même, dans la fenêtre comme par l'API. Rien à
   faire pour qui se sert de la fenêtre du paquet ; tant que le chiffrement des conversations est
   éteint, la page et le worker peuvent changer de version l'un après l'autre.
   Une application qui lit elle-même les événements ajoute les morceaux de `text`, comme en direct, et
   regarde en plus `fresh` : ce morceau-là remplace tout le texte reçu. Une application qui l'ignore
   montre le texte en double jusqu'à `done`, qui porte toujours la réponse finale. Une application qui répond
   elle-même peut donner son texte à `Chat::working()`, en troisième argument ; sans lui, seule
   l'étape se montre, comme avant.

   Un fichier joint plus tôt dans le fil, qu'aucun modèle réglé ne sait lire, ne fait plus refuser la
   photo jointe au dernier message : seuls les fichiers anciens que le modèle ne sait pas lire sont
   remplacés par une phrase, les autres partent. Un fichier ancien montré par un outil suit la même
   règle. Rien à faire.

   Un modèle dont le premier prix commence plus tard qu'aujourd'hui ne s'enregistre plus : ses appels se
   comptaient à zéro, hors des plafonds. Les réglages déjà gardés se lisent toujours, et `synapse:doctor`
   échoue sur ce modèle ; y écrire aussi le prix d'aujourd'hui. Tant que ce n'est pas fait, aucun autre
   réglage ne s'enregistre, et un `synapse:settings:import` qui a quelque chose à écrire échoue, donc arrête
   un déploiement qui le lance.

   Une réponse confiée à un worker qui casse après un outil n'est plus suivie comme si l'outil avait
   répondu, et ne se rejoue plus quand son échec lui-même ne peut pas s'écrire. Une application qui appelle
   elle-même `Chat::answerQueued()` appelle `Chat::failed()` quand il lève, comme avant : le fil
   dit travailler jusque-là. Le journal de l'application ne cite plus le message du fournisseur quand un
   passage rapide échoue, seulement la classe et le code de l'erreur.

   Les conversations peuvent se ranger chiffrées, avec le chiffreur et les clés de l'application
   (`synapse.conversation_cipher`, voir « Chiffrer les conversations »). Éteint, ce qui est le
   départ, rien ne change et rien n'est à faire. Allumé, aucune table ne change non plus, la recherche
   par les mots dans les fils se ferme, et ce qui était déjà écrit reste en clair, et lisible, jusqu'à
   `synapse:conversations:encrypt`. **L'allumer demande un ordre précis** : d'abord mettre en 0.45 tout ce
   qui touche aux fils (les pages, les workers, les commandes programmées), ensuite seulement écrire le
   réglage et tout relancer, enfin lancer la commande. Un processus resté en 0.44 efface pour de
   bon le nom et le résumé des fils chiffrés qu'il touche. Une fois allumé, il ne s'éteint pas et
   l'application ne revient pas à la 0.44 : ce qui a été chiffré serait illisible, ou perdu. Une application qui dessine ses écrans par l'API lit `searchable` dans `GET /reglages`
   avant de montrer un champ de recherche. Un gabarit de l'application qui remplace
   `threads/page.html.twig` reçoit `closed`, à respecter de même.

   La 0.46 ne change aucune table.

   Une application qui a `symfony/ai-bundle` voit ses outils décrits par sa fabrique
   (`ai.tool_factory`) : un champ dont les choix viennent d'un service
   (`#[Schema(provider: …)]`) marche sans rien brancher. Celle qui redéfinissait `synapse.toolbox` et
   `synapse.toolbox.local` pour cela peut retirer ces deux définitions ; les garder ne casse rien.
   La fabrique garde ces choix tant que le processus vit : le service rend les mêmes à toutes les
   personnes, jamais ceux d'une seule, sinon l'une verrait ceux d'une autre.
   Sans `symfony/ai-bundle`, rien ne change.

   Un modèle de secours peut venir d'une autre famille même quand la réflexion est réglée : chaque
   modèle la reçoit dans ses mots, et un modèle de la famille `openai`, qui ne la règle pas, répond
   sans. L'enregistrement n'est plus refusé : les réglages, l'importation, `synapse:declaration:check`
   et `synapse:doctor` le signalent. Une application qui refaisait elle-même l'appel sur un autre
   modèle peut nommer ce modèle en secours. Rien à faire pour les autres.

   Un usage peut attendre et redemander le même modèle quand le quota du fournisseur est atteint :
   `purposes.<usage>.quota_retry` (voir « Les niveaux »). Éteint au départ : sans lui, rien ne
   change. Une application qui bouclait elle-même sur ce refus peut retirer sa boucle et écrire ce
   réglage. Avec lui, l'erreur d'un essai qu'un autre a suivi s'écrit `rate_limited_retried` au
   journal (`QuotaRetry::RETRIED`) ; `rate_limited` reste celle du dernier.

   L'enregistrement de l'onglet « Modèles » garde les réglages d'une tâche qui ne portait que
   `searches`, `quick` ou `quick_tools`, qu'il effaçait.

   Les encadrés des pages de suivi se lisent de haut en bas, le titre au-dessus de la liste.
   `synapse:doctor` échoue quand `synapse.admin.layout` nomme un gabarit absent alors que les pages
   de suivi sont importées, ou `synapse.chat.layout` alors que les connecteurs sont branchés (leur
   page d'accord l'étend) : y écrire le bon nom. Pour la discussion seule, il le signale sans
   échouer. Une application dont le gabarit n'étend pas celui du design system vérifie qu'il charge
   ses trois feuilles (voir « Les feuilles du design system »).

   La 0.47 ne change aucune table.

   La température, les proportions et la taille d'une image s'écrivent sous un nom commun à toutes
   les familles (`Gateway::TEMPERATURE`, `Gateway::IMAGE_RATIO`, `Gateway::IMAGE_SIZE`, voir la fin
   de l'étape 5). Une application qui écrivait `generationConfig` peut le remplacer : un secours
   d'une autre famille reçoit alors le même réglage. Les options écrites à la façon d'un fournisseur
   partent comme avant.

   Une application peut donner elle-même les clés d'OVH et de Vertex AI, au moment de chaque appel
   (`synapse.ovh.keys`, `synapse.vertex.keys`, voir l'étape 2). Celle qui avait écrit ses propres
   plateformes pour relire une clé en base peut les retirer : ses modèles nomment alors
   `synapse.platform.ovh` et `synapse.platform.vertexai` dans les réglages. `api_key` et
   `GOOGLE_APPLICATION_CREDENTIALS` marchent comme avant : rien à faire pour qui les garde. Un
   déploiement qui s'arrête sur l'échec de `synapse:doctor` enregistre la clé avant, ou ne le lance
   qu'après la première saisie : une clé qui manque à un modèle choisi le fait échouer.

   Un jeton que Google refuse (compte révoqué, fichier absent, droits retirés), une panne de Google
   ou une coupure à ce moment-là se lisent comme les échecs d'un modèle : le secours est essayé, et
   sans lui l'application reçoit `ModelUnavailable`, au lieu de l'erreur brute de `google/auth`. Une
   application qui attrapait cette erreur attrape désormais celle-là. `synapse.ovh.http_client` nomme
   le client HTTP qui appelle OVH, comme `synapse.vertex.http_client`.

   La 0.48 ne change aucune table, et ne demande rien à une application.

   Un modèle de Gemini ne reçoit plus un niveau de réflexion qu'il ne prend pas : `minimal` part
   comme `low` vers 3.7 Flash, 3.8 Flash, 3.1 Pro et les Gemini 4 du catalogue. Cette réflexion se
   paie, et se compte sous le plafond d'écriture : une application réglée en `minimal` sur l'un
   d'eux relève un plafond serré, ou prend 3.5 Flash-Lite, qui garde `minimal`. Un modèle d'images
   reçoit le niveau du dessous qu'il prend : `low` et `medium` partent comme `minimal` vers 3.1 Flash
   Image et Flash-Lite Image, `low` comme `minimal` vers Nano Banana 2.1 et 3 ; 3 Pro Image reçoit
   toujours `high`.

   Une recherche sur internet qui porte une rue comme « 12 Grande Rue », ou un jour et un mois peu
   après « né » ou « naissance », ne part plus : `WebResearch` la refuse en disant pourquoi ; un appel
   qui cherche par la porte répond sans chercher, et le journal de l'application le dit. Une date de
   naissance que rien n'annonce part encore : l'application qui la connaît la donne parmi les noms
   privés (`PrivateNames`).

   La réponse d'un serveur de `mcp_clients` se lit jusqu'à dix millions d'octets, une fois
   décompressée, au lieu d'être sans borne : au-delà, l'appel échoue comme devant un serveur en panne.
   `max_bytes` la règle par serveur ; une application qui la bornait elle-même peut retirer son client.

   La 0.49 ne change aucune table.

   Dans les pages de suivi, « N n'ont pas abouti » ouvre ces N appels, et plus les seuls échoués, sur
   la période, la tâche, le modèle et la personne que la page montrait. La liste des appels a donc deux
   filtres de plus : « non abouti (tous) » et la période. Une application qui implémente elle-même
   `CallLog` lit le nouveau critère `CallQuery::$unsuccessful` ; celle qui passe la recherche au journal
   du paquet, ou qui s'en remet à `CallQuery::matches()`, n'a rien à faire.

   `synapse:doctor`, l'import des réglages et l'aperçu nomment les modèles dont les recherches sur
   internet se comptent à zéro alors que le catalogue en connaît le prix : la dépense annoncée peut
   être trop basse sans que rien ne le dise. Gemini offre des recherches chaque mois : tant qu'on ne
   les dépasse pas, zéro reste juste. C'est un avis, qui ne fait échouer aucune commande.

   La 0.50 ne change aucune table.

   Rien à changer dans une application. Après un appel coupé par le délai, le modèle de secours ne part
   que si les plafonds le permettent encore : l'appel lève alors `CeilingReached` au lieu de
   `ModelUnavailable`. Un appel d'empreintes coupé se compte lui aussi, au prix du texte envoyé. Le
   message d'un serveur MCP en panne ne montre plus que le nom du serveur, sans le reste de son
   adresse. La carte et la liste des tâches ne comptent plus deux fois un appel quand le journal
   s'écrit pendant leur lecture.

   `synapse:doctor --live` essaie un modèle de voix en lui donnant une phrase à lire : il échouait à
   tort sur un modèle qui marche.

   Les pages de suivi tiennent dans leur cadre à toutes les largeurs, disent ce que donne un choix
   laissé « comme son type » et nomment les réglages en mots ; le graphique des dépenses a une échelle,
   et ses chiffres dans un repli. Une application qui remplace un gabarit du paquet compare le sien :
   au catalogue, `input_shown` et `output_shown` remplacent `currency` ; aux réglages, `purpose.answer`
   et `purpose.ceiling` portent déjà leur monnaie ; la page d'une version reçoit pour chaque changement
   un nom (`name`) et des valeurs en mots.

   La 0.51 ne change aucune table.

   Une application qui supprime des comptes appelle `AccountEraser::erase($account)` à ce moment-là
   (« Un compte qui disparaît », plus bas) : tout ce que le paquet garde de ce compte s'efface, ou
   perd son nom quand la ligne sert à d'autres. L'appel se fait **avant** de supprimer la ligne du
   compte et sa clé de chiffrement, et dans une transaction. Elle retire alors ses propres requêtes
   qui effacent un compte dans les tables du paquet ; celles qui effacent par ancienneté restent à
   elle. Pour les comptes déjà supprimés, l'appeler une fois pour chacun : leurs tâches programmées
   passent encore, et se paient. Si leurs fils étaient chiffrés par une clé qui n'existe plus, ils
   s'effacent sans se lire : l'application efface elle-même les fichiers qu'elle rangeait pour eux.

   L'adresse d'un serveur ajouté par une personne ne se montre plus que par son origine,
   « https://hôte » (`ServerConnection::$address`) : un écran distingue deux services du même hôte par
   leur nom (`$title`). Une ligne d'avant perd son chemin en base
   quand elle se réécrit, à son prochain essai ou à sa prochaine connexion ; pour le retirer tout de
   suite, une fois, avec PostgreSQL :

   ```sql
   UPDATE synapse_added_server SET address = substring(address from '^https?://[^/?#]+')
   WHERE address ~ '^https?://[^/?#]+[/?#]';
   ```

   La recherche dans la mémoire ne rend plus une note que la personne a oubliée, et `FactChunks` n'en
   fait plus de morceau : le rangement suivant retire ceux qui restent. Un fait fermé pour une autre
   raison se trouve toujours, et se lit comme fermé même avant ce rangement. Oublier une note oublie
   aussi celles qui avaient été fondues en elle.

   Le message d'erreur d'un serveur MCP perd aussi une clé de son adresse que le serveur citerait
   seule, et garde entiers les noms de serveurs.

   La 0.52 ne change aucune table. Elle demande PCRE 10.40 au moins, que PHP 8.4 embarque ; Composer
   refuse la mise à jour sur un PHP lié à une version plus ancienne, sauf avec `--ignore-platform-reqs`,
   qui ne vérifie rien. Rien d'autre à changer.

   Ce qu'un serveur MCP répond quand il échoue, message d'erreur ou résultat d'outil, ne montre plus
   au modèle ni au journal les clés que l'application lui envoie dans ses en-têtes. Une clé de moins de
   huit caractères, ou que le serveur réécrit, ne se reconnaît pas. Un résultat d'outil en erreur ne
   garde que son texte : la cause et les liens vers d'autres serveurs restent, l'adresse du serveur
   appelé s'arrête à son origine, sauf quand il la réécrit ou la colle à une autre. Un résultat réussi
   ne change pas.

   Un signe que personne ne voit se retire de ce que la personne lit et accepte : une action et les
   noms de ses champs, une réponse proposée, une question, une note, le nom d'un outil distant.
   L'action faite est celle que la carte montre. Un texte fait pour tromper reste refusé, et le modèle
   apprend dans quel champ ; une action dont une valeur ne s'écrit pas l'est aussi. Les émojis composés
   et les écritures qui ont besoin de ces signes restent entiers, sauf les drapeaux de l'Angleterre, de
   l'Écosse et du pays de Galles, faits de lettres invisibles, qui font refuser une action. Une note ou une action déjà gardée ne
   change pas.

   La 0.53 ne change aucune table. `synapse:doctor` contrôle aussi
   `synapse.ovh.api_key` et `synapse.vertex.project_id` : une valeur vide, ou une variable
   d'environnement absente, le fait échouer quand un modèle choisi en a besoin. Il échoue aussi quand
   les pages de suivi sont branchées sans `symfony/asset`. Une livraison qui s'arrête sur son échec
   le lance donc là où sont les clés : dans le worker, si le conteneur web n'en a pas. Il dit ce qui
   manque avant ce qui est seulement à savoir.

   Une action qui attend un accord, quand son outil ne la décrit pas lui-même, se lit un champ par
   ligne (`PendingGesture::$description`). Une application qui montre ce texte dans sa propre carte lui
   garde ses sauts de ligne, et replie en retrait une ligne trop longue (`.synapse-line` de
   `chat.css`). Le texte de `Gesture::describe()` garde aussi ses sauts de ligne sur la carte du paquet.
   Les accords déjà en attente gardent leur texte. La carte réduit les suites d'espaces et de lignes
   vides d'une valeur ; l'action les garde. Un nom de champ qui n'est pas fait de lettres sans accent,
   de chiffres, de points et de tirets s'y lit entre guillemets. Une application dont les feuilles de
   style ou les scripts gardent la même adresse d'une version à l'autre fait recharger `chat.css` et
   `synapse_chat_controller.js`, sans quoi les champs se suivent sur une ligne ; une page déjà ouverte
   se recharge aussi.

   Une action qui porte un champ que son outil ne connaît pas, à quelque profondeur qu'il soit, ou deux
   champs dont les noms se lisent pareil (à des espaces ou des guillemets près ; à l'intérieur d'une
   valeur, à des espaces près), n'est plus proposée à la personne : le modèle apprend lequel et la
   refait. Un outil qui se décrit lui-même (`Gesture`) n'est pas concerné par le champ inconnu, ni un
   outil distant dont le schéma admet d'autres champs. Un test qui compare le texte d'une action en
   attente est à reprendre.

   La 0.54 ne change aucune table. Elle ne demande rien, sauf à une application dont
   `TwoStageWake::instructions()` enregistre ou compte quelque chose (voir plus bas). Un réveil à deux
   étages s'estime sur ce qu'il va vraiment envoyer, et sa réflexion ne part que s'il reste de quoi
   payer son premier envoi, puis décider. Une application dont l'envoi est gros verra donc des
   réflexions freinées avant de payer, là où elles étaient coupées après avoir payé, avec le plafond pour raison. Une réflexion dont le
   plafond ne laisse la place que d'un appel est freinée aussi, même si cet appel aurait suffi à
   décider. Un tri dont le message dépasse `triageTokens` peut l'être aussi. Une réflexion qui aboutissait
   juste sous son plafond est donc freinée : l'estimation compte deux réponses aussi longues que
   `stepOutput` le permet, même si elles sont d'ordinaire plus courtes. Pour les laisser partir :
   relever le plafond, et la réserve (`ceilings.reserve`) si elle est taillée au plus juste pour un
   réveil, raccourcir le résumé, ou régler `stepOutput`, sans lequel chaque appel compte tout ce qu'il
   a le droit d'écrire. Le texte se compte comme chez Claude, un token pour deux octets : un autre
   fournisseur en compte d'ordinaire moins, et l'estimation d'avant le premier envoi y est trop
   haute. À l'inverse, chez Claude, des lectures refusées à tort passent : ce qui est en cache se compte au prix
   du cache, si les réglages du modèle disent `cache_read` et `cache_write`.

   `thinkTokens`, `stepTokens` et `triageTokens` restent acceptés. `thinkTokens` ne plafonne plus
   l'estimation quand partir et décider coûte plus ; `stepTokens` et `triageTokens` sont des
   planchers, et `stepTokens` ne compte plus pour le premier envoi. Une application qui les avait
   relevés pour compenser une estimation trop basse peut les retirer.

   `TwoStageWake::instructions()` est maintenant demandée avant de vérifier le plafond, pour mesurer
   ce qui partirait : elle peut l'être sans qu'aucun appel parte. Une application qui y compte ses
   appels, ou y change quelque chose, est à reprendre.

   Un mot d'un réveil qui porte un numéro, un courriel ou une adresse web n'est plus perdu : il
   revient une fois à la réflexion, qui le redit sans lui, si un appel de plus tient sous les
   plafonds. Au second tour, un contact redit est retenu, même sous ses déguisements courants, avec la
   même raison qu'avant, écrite une seule fois ; celui qui se glisse dans `why`, `about`, `leaving` ou
   `at`, ou dans la raison du tri, est retiré, et `deliver()` peut donc recevoir un `why` vide.
   `PublicText` ne change pas. Rien à faire dans l'application.

   La 0.55 ne change aucune table, et ne demande rien : sans nouveau réglage, tout se passe comme en
   0.54. Quatre protections peuvent maintenant se couper, pour toute l'application, dans l'onglet
   « Outils et options » ou dans le document de réglages (`protections`), et une application peut y
   ajouter les siennes : voir « Les protections qui se coupent ». Une application qui donne son propre
   texte à `synapse.safeguards` et coupe `private_search` y vérifie sa phrase sur les recherches : elle
   ne suit le réglage que si elle est restée celle du paquet, mot pour mot.

   Une application qui construit elle-même `Gateway`, `Assistant`, `TwoStageWaker` ou `WebResearch`
   lui passe le service `Protections` (argument `protections`) : sans lui, leurs protections restent
   actives quoi que disent les réglages. Ce que l'application contrôle de son côté ne suit pas les
   réglages non plus : ses propres filtres (`PublicText`), et son service `Approvals`, qui reçoit
   toujours `outside`, le fait que la réponse a lu un texte venu du dehors. Pour les suivre, elle
   demande à `Protections` si la protection est active.

   La 0.54 refuse la clé `protections`, que les réglages ne portent que si une protection est coupée.
   Avant d'y revenir, remettre toutes les protections sur « Active » et enregistrer ; sans protection
   coupée, rien à faire. Une protection laissée active n'y laisse pas de trace : un fichier de réglages
   qui la coupe la coupera à la prochaine mise en ligne (`--add-missing`), et l'import le dira.

   La 0.56 ne change aucune table, et ne demande rien. Elle apporte un outil commun, `run_code` :
   l'assistant écrit un programme Python et le fait exécuter dans un conteneur fermé. Il n'existe que
   dans une application qui le demande et pose ce conteneur : voir « Les calculs en Python ».

   Une application qui a son propre écran et ajoute l'outil y prend trois choses de l'API : une ligne
   de `trace` peut porter `code` et `result`, `files` d'une réponse peut porter les fichiers qu'un
   programme a faits, et il peut y en avoir plusieurs. Sans l'outil, l'API rend ce qu'elle rendait.
   Une application qui redéfinit les gabarits `chat/elements/_trace.html.twig` ou `_file.html.twig` les
   reprend pour montrer le programme et ces fichiers ; les siens continuent de marcher sans cela.

   `SecretMask` lit un tableau découpé par « ; » ou « | » cellule par cellule : un relevé ou un
   inventaire arrive lisible au modèle, au lieu de lignes réduites à « ••• ». Une colonne ou une
   cellule qui nomme un secret (« mot de passe », « code », « api_key ») cache sa valeur, même banale.
   Dans les autres colonnes, un mot tout en lettres, un nombre ou un code de moins de six signes se
   lit désormais, même si sa ligne était cachée ; une référence d'article de six signes ou plus qui mêle
   lettres et chiffres reste cachée. Deux nombres joints par
   un signe et un mot de passe sans chiffre s'y lisent aussi. Un tableau de mots de passe garde donc un
   en-tête qui le dit. Rien
   à faire ; dans la mémoire à faits, les morceaux qui portent un tel tableau se rangent à nouveau, une
   fois.

   Les réglages ne gardent l'option `run_code` que coupée ou laissée au choix. Avant un retour à la
   0.55, la remettre sur « toujours activée » et enregistrer.

   Avec l'outil, poser un plafond par personne : un programme peut faire redémarrer le bac à sable, et
   chaque passage peut laisser 5 Mo de fichiers en base.

   ```json
   "ceilings": {"gestures": {"run_code": {"max": 30, "hours": 24}}}
   ```

   La 0.57 ne change aucune table, et ne demande rien. Elle apporte un outil commun, `browse_web` :
   l'assistant fait ouvrir une vraie page web dans un navigateur fermé, par un assistant de lecture qui
   ne reçoit que la question et l'adresse. Il n'existe que dans une application qui le demande, nomme
   son usage et pose ce navigateur : voir « Les pages web lues dans un navigateur ».

   Une application qui a son propre écran et ajoute l'outil lit la lecture d'une page dans l'API : une
   ligne de `trace` peut porter `page` (`steps`, `url`, `title`, `image`). Celle qui redéfinit le gabarit
   `chat/elements/_trace.html.twig` le reprend pour montrer cette carte ; le sien continue de marcher
   sans cela, et la lecture y compte comme un outil. Sans l'outil, l'API rend ce qu'elle rendait.
   Pendant une lecture, l'événement `step` arrive plusieurs fois pour le même outil, et son `label` peut
   porter des mots de la page : l'afficher en texte, jamais en HTML.

   Une application qui reconnaît elle-même les textes venus du dehors (`OutsideText`, `search_web`) doit
   traiter `browse_web` pareil : il rend un `ReadPage`.

   Chaque lecture peut garder une image de 300 Ko en base : poser un plafond par personne.

   ```json
   "ceilings": {"gestures": {"browse_web": {"max": 30, "hours": 24}}}
   ```

   La protection « Aucun moyen de contact » (`contacts`) masque aussi les courriels et les téléphones du
   compte rendu d'une page. La page des réglages décrit autrement les protections `private_search` et
   `contacts`, même sans l'outil ; rien d'autre ne change pour qui ne l'a pas.

   Les réglages ne gardent l'option `browse_web` que coupée ou laissée au choix. Avant un retour à la
   0.56, la remettre sur « toujours activée » et enregistrer.

   La 0.58 ne change aucune table, et ne demande rien. Une application qui sert un modèle par une
   plateforme à elle, en plus de l'API, peut lui donner un nom de fournisseur dans les pages de suivi :

   ```yaml
   synapse:
       platforms: ['ai.platform.anthropic', 'app.platform.by_plan']
       platform_labels:
           app.platform.by_plan: 'Abonnement'
   ```

   Dans le catalogue, l'interrupteur d'un modèle servi deux fois n'agit plus que sur sa ligne. Une entrée
   retirée sous un nom à elle ne se réactive pas d'un clic : revenir à une version qui l'avait, par « Les
   versions ». Un modèle choisi par l'étape d'une tâche ou par un préréglage de l'application a maintenant
   son interrupteur grisé, et sa bulle dit où il sert ; l'enregistrement était déjà refusé.

   Une application qui remplace `admin/catalog.html.twig` ajoute au formulaire de l'interrupteur le champ
   caché `name` (`row.alias`) ; sans lui, il agit comme en 0.57.

   La 0.59 ne change aucune table, et ne demande ni clé à ajouter, ni réglage à refaire. Elle
   refait deux pages de réglages. « Modèles » montre chaque niveau sur une ligne, avec les tâches qui le
   suivent, et n'a de ligne à part que pour une tâche réglée autrement ; le second modèle de secours s'y
   choisit. « Outils et options » se lit en trois parties : Options, Protections, Outils.

   `/reglages/fonctions` n'ouvre donc plus que les options : les protections sont à
   `?partie=protections`, les outils à `?partie=outils` (`/outils` y mène toujours). Un lien, ou un test,
   qui les cherchait à la première adresse en change. La page des outils ne montre plus les paramètres
   que le contexte remplit.

   Ce qui se lisait « préréglage » se lit « niveau » partout, messages des commandes compris ; le code et
   les réglages gardent `Preset` et `presets`.

   Facultatif : ranger les outils sous des groupes (`tool_groups`), donner à une protection de
   l'application ses deux phrases courtes (`guards`, `risk`). Un outil servi par `#[McpTool]` s'affiche
   sous son `title`.

   Enregistrer une tâche sans modèle à elle n'écrit plus de secours pour elle : il ne servait jamais. Un
   modèle dont tout le prix est à zéro n'est plus signalé pour ses recherches à zéro.

   Une application qui remplace `admin/settings.html.twig` ou `admin/_tool_row.html.twig` reprend le
   nouveau gabarit : les données que la page reçoit ont changé (`levels`, `apart`, `free`, `extras`,
   `features` par sujet, `tools` par groupes), et les anciennes classes `synapse-purposes`,
   `synapse-given`, `synapse-stage-row` et `synapse-tool-*` n'ont plus de style. `Protections::all()`
   rend aussi `guards` et `risk`.

   La 0.60 ne change aucune table, et ne demande rien. Un appel à Claude qui garde son début en cache
   (`Gateway::CACHED`, ou des outils offerts) garde maintenant sa consigne à part : deux messages d'une
   même discussion, envoyés à moins de cinq minutes d'écart, ne paient plus deux fois la consigne et les
   outils au prix fort. Il faut pour cela que la consigne ne change pas d'un message à l'autre : la date du
   jour convient, l'heure non. Une plateforme de Claude que l'application
   construit elle-même reçoit le répartiteur d'événements (`$eventDispatcher` de la `Factory`) ; sans
   lui, elle reste comme en 0.59. Construite avec `cacheRetention: 'long'`, elle mêle des marques d'une
   heure et de cinq minutes, que l'API refuse : la construire avec `'none'`.

   Un écouteur de `ResultEvent`, `ResultConvertedEvent` ou `ResultErrorEvent` ne trouve plus la consigne
   dans les messages de ces appels : elle est dans l'option `system`. Un écouteur d'`InvocationEvent` la
   lit encore à sa place, sauf s'il passe après la priorité -1024.

   La 0.61 ajoute une table, `synapse_prompt_version`, pour les consignes modifiées à l'écran : une
   migration la crée. Tant que l'application ne déclare aucune consigne modifiable, la table reste
   vide et `synapse:doctor` ne la dit que « à savoir ». Passer la migration avant de déclarer une
   consigne : sans la table, un appel qui la demande s'arrête, et la page des tâches ne s'ouvre plus.
   Sous PostgreSQL :

   ```sql
   CREATE TABLE synapse_prompt_version (prompt VARCHAR(64) NOT NULL, saved_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, author VARCHAR(190) NOT NULL, note VARCHAR(500) DEFAULT NULL, text TEXT DEFAULT NULL, origin TEXT NOT NULL, id UUID NOT NULL, PRIMARY KEY (id));
   CREATE INDEX synapse_prompt_version_latest ON synapse_prompt_version (prompt, id);
   ```

   Facultatif : déclarer ses consignes (`PromptList`) pour qu'elles se changent à l'écran (voir « Les
   consignes modifiables »). Sans cela, elles restent celles du code, et un `TaskShowcase` les montre
   comme avant.

   Un texte du dehors encadré (`Fence`, `OutsideText`) et placé dans la consigne compte maintenant comme
   celui d'un message : une réponse qui l'a lu demande l'accord de la personne avant un geste, même
   réglé sur « Toujours autoriser ». Une application qui n'encadre qu'à l'intérieur de ses messages n'y
   voit aucune différence.

   La fiche d'une tâche change de forme : « En bref », « Ce qu'elle envoie au modèle », « Ce qu'elle en
   fait », puis ses noms dans le code. Ce qui se lisait « Non décrit » s'y lit « Texte sans nom »,
   « Ce qu'elle lit » devient « Ce qu'elle envoie au modèle », et le repli « Ce qu'elle envoie » devient
   « Lire la consigne et un exemple », ou « Voir un exemple ». Une
   application qui remplace `admin/tasks.html.twig` reprend le nouveau gabarit : la fiche est dans
   `admin/_task_card.html.twig`. Un test d'application qui lit ces mots les met à jour. Qui construit
   `TasksScreen` ou `AdminController` à la main n'a rien à changer : leur dernier argument est
   facultatif.

   La 0.62 ajoute une colonne à `synapse_conversation`, qui dit d'où vient le titre d'un fil : une
   migration l'ajoute **avant** la mise à jour, car sans elle un fil ne se lit ni ne s'enregistre
   plus, même sans `title_purpose`. Sous PostgreSQL :

   ```sql
   ALTER TABLE synapse_conversation ADD title_source VARCHAR(16) DEFAULT NULL;
   ```

   Facultatif : faire écrire le titre des fils par un modèle (`synapse.title_purpose`, voir « Les
   fils de discussion »), sous un usage à déclarer, avec sa tâche si l'application en déclare. Le
   modèle de cet usage reçoit alors le début des trois premiers échanges de chaque fil. Sans ce
   réglage, rien ne change : un fil porte le début de son premier message.

   Une application qui range elle-même ses fils (son propre `Conversations`), ou qui refait un
   `Conversation` avant de l'enregistrer, y garde `Conversation::$titleSource` ; sans cela, un titre
   écrit par le modèle passe pour choisi et ne se revoit plus. Une réponse qu'elle pose elle-même
   (`Chat::post()`) n'écrit pas de titre : appeler `Chat::retitle()` pendant les premiers échanges du
   fil, et pas au-delà, car chaque appel se paie. Le dernier argument de `Chat` et de `Conversation`
   est facultatif : les construire à la main marche comme avant.

   La 0.63 ne change aucune table et ne demande rien. Dans la fenêtre d'une consigne, les variables et les
   mots à garder ressortent dans le texte, et un clic dans la liste les ajoute à l'endroit du curseur. Une
   application qui remplace `admin/prompt.html.twig` garde le sien, qui marche comme avant ; pour en
   profiter, elle reprend le nouveau. Les variables et les mots à garder y sont des boutons, dans une
   liste chacun : un test d'application qui les lit se met à jour.

4. Enregistrer les premiers réglages, puis vérifier :

   ```bash
   bin/console synapse:settings:import reglages.json --author="console:anne" --note="Premiers réglages"
   bin/console synapse:doctor --live
   ```

   Un fichier de réglages ressemble à ceci (les prix sont par million de tokens, au plein tarif,
   dans la monnaie de la facture du fournisseur ; les chiffres ci-dessous sont des exemples, les
   vrais se prennent sur la page de prix de chaque fournisseur ; `claude`, servi depuis `global`,
   prend les siens au catalogue) :

   ```json
   {
       "currency": "EUR",
       "exchange_rates": {"USD": 0.92},
       "zones": {"default": "eu", "purposes": {"research": "any"}},
       "roles": {
           "light": {"model": "flash-eu", "fallbacks": ["flash-eu-ancien"]},
           "standard": {"model": "flash-eu", "thinking": "low"},
           "strong": {"model": "claude", "thinking": "high"}
       },
       "models": {
           "flash-eu": {"model": "gemini-4-hydrogen", "platform": "synapse.platform.vertexai", "region": "eu",
               "prices": [{"since": "2026-12-01", "currency": "USD", "input": 1.65, "cache_read": 0.0825, "output": 8.25}]},
           "flash-eu-ancien": {"model": "gemini-3.5-flash", "platform": "synapse.platform.vertexai", "region": "eu",
               "retires": "2027-05-19",
               "prices": [{"since": "2026-12-01", "currency": "USD", "input": 1.65, "cache_read": 0.165, "output": 9.90}]},
           "claude": {"model": "claude-opus-5-6", "platform": "ai.platform.anthropic", "region": "global"}
       },
       "ceilings": {"daily": 5, "purposes": {"chat": 2}}
   }
   ```

   Ce qu'il faut savoir en l'écrivant :

   - **Les prix.** Pour un modèle du catalogue, `family` et `prices` peuvent s'omettre : ils sont pris au
     catalogue à l'enregistrement et écrits dans la version, que l'importation annonce et que l'export
     montre. Une version suivante du paquet ne les change donc pas ; pour les reprendre, retirer `prices`
     du document et l'enregistrer. Ce que les réglages écrivent l'emporte toujours, en entier : une liste
     de prix ne se complète pas. Le prix reste à écrire quand le catalogue n'en est pas sûr, et le refus dit
     pourquoi : une autre région que la sienne (`global` pour Claude et Gemini, `eu` pour OVH) ou une
     région non dite, une autre famille, un modèle d'OVH servi par une autre plateforme, ou un prix qui varie
     d'un appel à l'autre (`claude-haiku-5-5` et `gemini-3.1-pro-preview` selon la longueur,
     `gemini-3.1-flash-lite` et `gemini-3-flash-preview` selon ce qui est envoyé). Le catalogue donne les prix
     publics, lus chez le fournisseur : un revendeur qui en pratique d'autres demande les siens.
   - **La région.** Une région isolée (`europe-west4`) ne sert pas tous les modèles ; `eu` et
     `global` en regroupent plusieurs, et servent les plus récents. `synapse:doctor --live` le
     vérifie, par une question d'un mot à chaque modèle. Google facture `global` et les autres
     régions à deux prix : prendre la ligne qui correspond.
   - **La zone des données.** Par défaut, les données de chaque usage restent en Europe (`eu`,
     `europe-…`) : un modèle servi depuis `global`, `us` ou une région non dite est refusé pour cet
     usage, même en repli. Un usage qui peut sortir d'Europe se nomme sous `zones.purposes` avec
     `any`.
   - **Les replis.** `fallbacks` nomme les modèles essayés ensuite, dans l'ordre, quand le
     fournisseur ne peut pas servir le précédent (modèle introuvable, quota, panne). Un accès
     refusé (clé ou compte) vaut pour toute sa plateforme : ses autres replis sont sautés, et le
     premier repli d'une autre plateforme est essayé. Une demande que le fournisseur refuse
     parce qu'elle est mal formée (un réglage qu'il n'accepte pas) ne passe à aucun repli : elle
     lève tout de suite, pour que la faute se voie et se corrige. Seule une demande qui porte un
     fichier ou des outils essaie le repli, puis repart sans ses fichiers : le modèle ne savait
     peut-être pas les prendre. Le journal garde le refus.
   - **La réflexion.** `thinking` (`minimal`, `low`, `medium`, `high`) se dit pour chaque modèle
     de Claude dans la forme que le catalogue lui donne : la plupart s'éteignent par `disabled`,
     Sonnet 5.5 par `between_tools`, Opus 5.5, Opus 5.6, Sonnet 5.6 et Fable ne s'éteignent pas
     et descendent à l'effort faible, Haiku 4.5 et Opus 4.5 réfléchissent dans un budget de tokens (2 048, 4 096
     ou 8 192, ramené sous la moitié du plafond d'écriture) et pas du tout en `minimal`. Un modèle
     absent du catalogue reçoit `disabled`. Un modèle de Gemini reçoit le niveau
     demandé, ou le plus proche qu'il prenne. Les notes qu'un modèle écrit entre deux outils
     reviennent en réflexions : elles repartent avec leur signature au tour suivant et ne
     comptent jamais dans la réponse. Une réflexion ne repart que derrière exactement ce qu'elle
     suivait : une consigne, un outil ou un message d'avant changés, ou une réponse reprise par un
     autre processus, la laissent de côté, là où Claude refuserait la demande. Un modèle qui
     réfléchit toujours compte sa réflexion sous le plafond d'écriture de l'appel : un plafond
     serré se relève d'environ 1 024 tokens pour un tri, à 16 000 pour un agent ou un document.
   - **Une forme imposée** (`response_format`) part à Claude dans les seuls mots de JSON Schema, et
     son JSON se lit dans le dernier texte de la réponse. Une réponse coupée, refusée ou qui n'a pas
     tenu la forme lève `UnfinishedAnswer`, payée et jamais rendue ; une forme manquée se redemande
     d'abord une fois au même modèle, puis à chaque repli.
   - **Le retrait.** `retires` porte la date que le fournisseur annonce ; dès ce jour le modèle
     n'est plus essayé, et `synapse:doctor` prévient un mois avant.
   - **Le nom.** `model` est le nom chez le fournisseur, quand il n'est pas celui des réglages.
   - **Un usage à part.** Sous `purposes`, un usage peut prendre un autre modèle que son rôle
     (`model`, `fallbacks`), une autre réflexion (`thinking`), d'autres allers-retours (`rounds`)
     ou un autre plafond par réponse (`answer`) :
     `"purposes": {"chat_fast": {"model": "flash-lite"}, "deep": {"rounds": 20, "answer": 0.2}}`.
   - **Un étage à part.** Sous `purposes.<usage>.stages`, un étage peut prendre un autre niveau
     (`role`), un modèle à lui (`model`, `fallbacks`) ou une autre réflexion (`thinking`) que ce que
     l'application déclare pour lui :
     `"purposes": {"note_care": {"stages": {"effort-2": {"role": "strong"}, "effort-3": {"model": "claude", "thinking": "high"}}}}`.
     Le modèle de l'étage vient, dans l'ordre, de son `model`, sinon de son niveau (le `role` des
     réglages, sinon celui qu'il déclare), sinon de la tâche elle-même (son modèle propre ou son
     niveau, et l'allure du fil) ; sa réflexion, de son `thinking`, sinon de celle qu'il déclare,
     sinon de celle de ce modèle. Un étage que l'application ne déclare pas, un niveau que personne
     ne tient ou un modèle non déclaré empêchent d'enregistrer.
   - **Les empreintes.** Le niveau « empreintes » se règle sous `roles.embedding`, avec un modèle
     d'empreintes du catalogue :
     `"roles": {"embedding": {"model": "empreintes"}}`, `"models": {"empreintes": {"model": "gemini-embedding-2", "platform": "synapse.platform.vertexai", "region": "global"}}`.
     La page de prix de Google ne donne Gemini Embedding que depuis `global` (`synapse:doctor --live`
     dit si une autre région le sert) : une tâche qui garde ses données en Europe doit alors se
     nommer sous `zones.purposes` avec `any` pour s'en servir.
   - **Les modèles ouverts.** Sur `synapse.platform.vertexai`, un nom « éditeur/modèle »
     (`openai/gpt-oss-120b-maas`) passe par la porte compatible OpenAI de la région, avec la
     famille `openai` et sans réflexion ; il demande `symfony/ai-generic-platform`.
   - **OVH.** Avec `synapse.ovh`, les modèles s'activent dans la vue « catalogue » des réglages, ou
     s'écrivent :
     `"gpt-oss-120b": {"platform": "synapse.platform.ovh", "region": "eu"}`,
     et pour les empreintes
     `"bge-m3": {"platform": "synapse.platform.ovh", "region": "eu"}`.
     Des réglages tenus en USD (`currency`) demandent aussi le taux de l'euro
     (`"exchange_rates": {"EUR": 1.09}`), sans quoi ces modèles ne s'enregistrent pas.
     Leur réflexion ne se règle pas : un `thinking` écrit pour eux, ou pour le niveau dont ils
     sont le secours, ne leur est pas envoyé, et les réglages le signalent. OVH héberge ces modèles en France : la
     région « eu » les garde ouverts aux usages dont les données restent en Europe. `bge-m3` rend des
     empreintes de 1 024 nombres, et d'aucune autre longueur : la mémoire qui s'en sert écrit
     `synapse.memory.dimensions: 1024`, sans quoi elle se cherche par les mots seuls. Il ne lit pas le
     titre d'un morceau : ce qui doit compter dans la recherche s'écrit dans son texte.
   - **Les recherches.** `purposes.<usage>.searches` borne les recherches sur internet d'une
     réponse de cet usage, toute la réponse comprise ; l'option `Gateway::MAX_SEARCHES` d'un
     appel peut en demander moins, jamais plus (voir « Les limites »).
   - **La mise de côté.** `set_aside.after` (3 par défaut) dit après combien d'échecs de suite
     chez son fournisseur un modèle est mis de côté, `set_aside.minutes` (`[5, 15, 60, 240]` par
     défaut) la pause de chaque nouvel échec, la dernière servant ensuite (voir « Les niveaux »).
   - **Le quota atteint.** `purposes.<usage>.quota_retry: {times: 2}` fait attendre, puis redemander
     le même modèle, avant de passer au secours ou d'échouer ; sans ce réglage, le secours sert
     aussitôt (voir « Les niveaux »).

5. Appeler la porte :

   ```php
   $answer = $gateway->ask(AiPurpose::Sorting, $messages, context: new CallContext(account: $userId, subject: 'note:'.$noteId));
   ```

   Tant qu'aucun réglage n'est enregistré, l'appel lève `NoSettings` ; un plafond atteint lève
   `CeilingReached` ; quand aucun modèle ne sait faire ce dont la tâche a besoin, il lève
   `NoAbleModel` ; dans ces cas, l'appel n'est pas parti. Quand aucun modèle du rôle n'a pu
   répondre, l'appel lève `ModelUnavailable`, qui dit pour chacun pourquoi.

   Une réponse peut ne permettre qu'une partie des outils de l'application, en les nommant :

   ```php
   $assistant->answer(AiPurpose::Contact, $messages, tools: ['enregistrer_affaire']);
   ```

   Une application qui tient elle-même sa boucle d'agent (un agent de Symfony AI, un
   orchestrateur) la pose sur `Agent\GatewayPlatform`, et nomme l'usage de chaque appel dans ses
   options :

   ```php
   $agent->call($messages, [GatewayPlatform::PURPOSE => AiPurpose::Chat, GatewayPlatform::CONTEXT => $context, 'stream' => true]);
   ```

   **Les empreintes** — la suite de nombres qui dit le sens d'un texte, pour chercher par le sens —
   passent aussi par la porte :

   ```php
   use ArnaudMoncondhuy\Synapse\{CallContext, EmbeddingTask, EmbeddingText};

   // Des morceaux à ranger, chacun avec le titre de son document s'il en a un.
   $documents = $gateway->embed(AiPurpose::Memory, [new EmbeddingText($texte, $titre), 'un texte sans titre'], EmbeddingTask::Document, 3072, new CallContext(account: $userId));
   // Une recherche (jamais de titre).
   $query = $gateway->embed(AiPurpose::Memory, [$recherche], EmbeddingTask::Query, 3072);

   $query->vectors[0];      // list<float>, une empreinte par texte, dans l'ordre reçu
   $query->model;           // « gemini-embedding-2 », à garder avec chaque empreinte
   $query->tokens;          // comptés par le fournisseur, sinon estimés à un pour quatre caractères
   $query->cost;            // Money, dans la monnaie de la facture ; referenceCost dans celle des plafonds
   ```

   Le modèle vient des réglages : le modèle propre de la tâche (`purposes.<usage>.model`), sinon
   celui de son niveau — `Role::Embedding`, le niveau « empreintes » (`roles.embedding`), pour une
   tâche qui le demande —, et seulement un modèle d'empreintes du catalogue
   (`KnownModel::EMBEDDING`) : un autre est sauté au profit de son modèle de secours, sinon l'appel
   lève `NoAbleModel` sans partir, et un tel modèle ne s'enregistre pas pour le niveau
   « empreintes ». La longueur attendue (`3072` ci-dessus, facultative) est vérifiée : une
   empreinte d'une autre longueur lève `EmbeddingMismatch`, et la réponse arrivée se paie ; une
   longueur plus courte que celle du modèle lui est demandée, une plus longue est refusée avant le
   départ. Au-delà de ce que le fournisseur accepte en un appel (50 textes chez Vertex AI, 25 chez OVH), la
   porte découpe : chaque appel passe les plafonds (jour, tâche, personne), s'écrit au journal et
   se paie, et tous sont servis par le modèle qui a servi le premier, pour que les empreintes
   rendues ensemble se comparent. La zone des données, les replis et les pannes qui disent leur
   cause (`ModelUnavailable`) sont ceux des autres appels. Les préfixes de tâche que demande
   Gemini Embedding (« title: … | text: … », « task: search result | query: … ») sont écrits par
   la plateforme (`Bridge\Google\VertexEmbeddings`, par `batchEmbedContents`) : l'application ne
   les écrit plus. Une autre plateforme reçoit la liste des textes et les options
   `Gateway::EMBEDDING_TASK`, `Gateway::EMBEDDING_TITLES` et `Gateway::EMBEDDING_DIMENSIONS`, et dit
   sa taille de lot en implémentant `Gateway\BatchesEmbeddings`. Rien de secret n'y est masqué
   d'office : une empreinte se protège comme le texte dont elle vient.

   Le client HTTP de Vertex se choisit sous `synapse.vertex.http_client`, celui d'OVH sous
   `synapse.ovh.http_client`, pour régler ses délais ou garder copie des échanges. Le jeton de Google
   se demande à part, en dix secondes au plus.

   Ce qui se règle à l'appel s'écrit une fois, sous un nom commun, et chaque modèle essayé, secours
   compris, le reçoit dans les mots de son fournisseur :

   ```php
   $gateway->ask(AiPurpose::Poster, $messages, [
       Gateway::TEMPERATURE => 0.8,
       Gateway::IMAGE_RATIO => '16:9',
       Gateway::IMAGE_SIZE => '2K',
   ], capabilities: [Capability::ImageOutput]);
   ```

   | Option | Ce qu'elle prend | Les modèles qui répondent sans elle |
   |---|---|---|
   | `PlatformOptions::MAX_OUTPUT_TOKENS` | la limite d'écriture, en tokens | aucun |
   | `response_format`, avec un schéma (`json_schema`) | la forme imposée | aucun |
   | `Gateway::TEMPERATURE` | un nombre de 0 à 2, ramené à 1 au plus pour Claude | Claude à partir de 4.7, et tout modèle de Claude absent du catalogue ; Claude Opus 4.5 et 4.6, Sonnet 4.6 et Haiku 4.5 quand ils réfléchissent ou que l'appel règle `top_p` ; `gemini-nano-banana-3` et `gemini-nano-banana-2.1` |
   | `Gateway::IMAGE_RATIO` | `1:1`, `3:2`, `2:3`, `3:4`, `4:3`, `4:5`, `5:4`, `9:16`, `16:9`, `21:9`, `1:4`, `4:1`, `1:8`, `8:1` | tout appel qui ne demande pas d'image ; pour `1:4`, `4:1`, `1:8` et `8:1`, `gemini-3-pro-image` et `gemini-3.1-flash-lite-image` aussi |
   | `Gateway::IMAGE_SIZE` | `512`, `1K`, `2K`, `4K`, `8K` | tout appel qui ne demande pas d'image, et un modèle qui ne sert pas cette taille : `512` n'existe que chez `gemini-3.1-flash-image`, `8K` que chez `gemini-nano-banana-3`, et `gemini-3.1-flash-lite-image` ne sert que `1K` |

   Une option qu'un modèle refuse se retire, sans faire échouer l'appel ; une valeur hors de ce
   tableau lève `\InvalidArgumentException` sans partir. Les modèles Gemini 3.6 Flash et suivants,
   3.5 Flash-Lite et Gemini 4 reçoivent la température, mais Google dit qu'ils n'en tiennent pas
   compte. Une option écrite à la façon d'un fournisseur (`temperature`, `generationConfig`) part
   telle quelle à tous les modèles, comprise ou non, et l'emporte sur le nom commun.

   `response_format` avec un schéma remplace le `responseMimeType` et le `responseSchema` de Gemini.
   Demander « du JSON » sans schéma (`json_object`) n'est compris que de la famille `openai` : pour
   les autres, donner un schéma, ou garder `generationConfig.responseMimeType` pour Gemini seul.

6. Dans les tests de l'application, remplacer la plateforme par `Bridge\Testing\ScriptedPlatform`,
   qui répond sans appeler personne et retient chaque appel, avec les outils proposés :

   ```yaml
   when@test:
       services:
           ArnaudMoncondhuy\Synapse\Bridge\Testing\ScriptedPlatform:
               arguments: ['Bonjour']
               public: true
           synapse.platform.vertexai: '@ArnaudMoncondhuy\Synapse\Bridge\Testing\ScriptedPlatform'
   ```

   Le test lit ensuite les appels reçus par `ScriptedPlatform::calls()`. Un `ToolCall` de Symfony AI
   à la place d'une phrase fait appeler cet outil au modèle.

7. Composer lit le paquet sur GitHub par son API, limitée à 60 requêtes par heure sans jeton : en
   cas de refus, lui donner un jeton le temps d'une commande (`COMPOSER_AUTH`).

## Les niveaux

Un **niveau** est ce qu'une tâche demande à la place d'un modèle : un nom lisible, un modèle,
ses secours et sa réflexion. Rapide, courant et puissant sont les trois niveaux de départ, sous
`roles` (`light`, `standard`, `strong`) ; l'image, la voix et les empreintes restent à part, sous
`roles` aussi. Une application ajoute les siens sous `presets` :

```json
"presets": {
    "econome": {"label": "Économe, chez Google", "model": "flash-eu", "fallbacks": ["claude"], "thinking": "low"}
}
```

Un nom de niveau s'écrit en minuscules, chiffres, `_`, `-` ou `.`, et ne reprend pas celui d'un
niveau de départ. Une tâche le nomme dans le code, en implémentant `PresetPurpose` (sa méthode
`preset()` rend le nom, ou nul), et un étage par `new Stage('reflechir', Role::Strong, preset:
'econome')` ; `role()` et le `Role` de l'étage servent quand la déclaration ne connaît pas ce
niveau. Les réglages le changent sous `purposes.<usage>.preset` et
`purposes.<usage>.stages.<étage>.preset`, qui passent avant le code. Des réglages d'avant, sans
`presets`, servent comme avant. `Settings::presetOf()` dit quel niveau de l'application sert
une tâche ou un étage, `Settings::startingPresetOf()` lequel des niveaux de départ
(`levelOf()`, son ancien nom, reste pour l'instant).

**La mise de côté.** Après plusieurs échecs de suite d'un modèle chez son fournisseur — accès
refusé, quota, panne, injoignable, modèle introuvable, jamais un refus de contenu —, la porte le
saute et passe à ses secours, pendant une pause qui s'allonge à chaque nouvel échec ; à la fin de
la pause, un seul appel le réessaie, et une réussite efface son compte. Chaque appel parti reste
au journal. Un modèle mis de côté sans autre choix est essayé quand même. Le compte vit dans la
table `synapse_model_rest`, partagée entre les requêtes et les processus qui durent (une migration
de l'application la crée) ; `model_rests` nomme un autre service. Les pages « Aperçu » et
« Modèles » montrent chaque modèle mis de côté (« claude-haiku-5-5 mis de côté jusqu'à 11 h 10
après 6 échecs de suite »), avec un bouton « Réessayer maintenant ».

**Le quota atteint.** Un fournisseur qui répond « trop de demandes » (429) sert souvent de nouveau
quelques secondes plus tard. `purposes.<usage>.quota_retry` fait redemander le même modèle, avec ou
sans modèle de secours :

```yaml
purposes:
    sorting:
        quota_retry:
            times: 2        # nouveaux essais d'un même modèle, de 1 à 5
            seconds: 1.5    # la première pause ; elle double à chaque essai (1,5 par défaut)
            longest: 30     # l'attente de l'appel, au plus, tous modèles ensemble (120 au plus)
```

Une attente demandée par le fournisseur (l'en-tête `retry-after`, le `retryDelay` de Google) allonge
la pause. Sans `longest`, un appel attend au plus 5 secondes, et 60 pour un travail de fond, que
personne n'attend (`CallContext::$background`) ; une réponse confiée à un worker (`$away`) a quelqu'un
devant l'écran, et une commande qui ne pose pas `$background` écrit `longest`. Une pause qui
dépasserait cette borne n'est pas commencée : le secours sert aussitôt, ou l'appel lève
`ModelUnavailable`. La borne vaut pour un appel au modèle ; une réponse qui en fait plusieurs peut
attendre à chacun. Dans une page, au-delà d'une dizaine de secondes, un serveur intermédiaire peut
couper la connexion. Seul un quota atteint se redemande ainsi, jamais une panne ni un accès refusé, et
le passage rapide n'attend jamais.

En mode debug, une réponse en flux d'une plateforme déclarée dans `ai.yaml` ne se redemande pas, et
son modèle de secours ne prend pas le relais : la barre de débogage de Symfony AI ne laisse voir le
refus du fournisseur qu'à la lecture du flux, une fois la porte passée. L'essai se fait donc avec
`APP_DEBUG=0`, comme en production.

Après la pause, les plafonds se vérifient de nouveau, estimation comprise : ce que d'autres appels ont
dépensé entre-temps peut arrêter celui-ci (`CeilingReached`). La demande garde pendant ce temps sa
place parmi les dix de la personne. Chaque essai s'écrit au journal, sans coût ; le modèle ne compte
qu'un échec pour la mise de côté, et la limite d'appels par heure de la personne ne compte que le
dernier essai de chaque modèle, qu'il ait répondu ou échoué. L'onglet « Modèles » montre le réglage
dans « Les tâches ».

Quand `Chat` fait la réponse, dans la page ou par un worker, un arrêt demandé pendant la pause est vu
en une seconde environ : aucun appel ne repart, et le fil dit la réponse arrêtée. Une application qui
fait la réponse elle-même (`Chat::working()`) ne voit la demande qu'à la fin de l'appel.

**Plus d'outil.** L'option `Gateway::NO_MORE_TOOLS => true` d'un appel interdit au modèle d'appeler
un outil pour cette réponse, ses outils restant déclarés : `tool_choice: {type: none}` chez Claude,
`tool_config.functionCallingConfig.mode = NONE` chez Gemini, `tool_choice: none` pour une porte
compatible OpenAI.

**Garder le début d'un appel.** L'option `Gateway::CACHED` d'un appel dit si son début se relira :
`true`, la porte demande à Claude de le garder en cache pour l'appel suivant (`cache_control:
{type: ephemeral}` à la racine de la demande, et une seconde marque au bout de la consigne, qui sert
au message suivant) ; `false`, elle ne le demande pas ; absente, elle le
demande quand l'appel offre des outils, donc quand il peut repartir au modèle derrière le même
début. Écrire ce cache coûte plus cher que de ne rien garder : un appel unique passe `false`.
L'option ne vaut que pour Claude, et ne part jamais chez le fournisseur. Elle ne commande que ces
deux marques : le pont de Symfony AI pose aussi les siennes (consigne, dernier outil, dernier message)
tant que la plateforme de Claude n'est pas construite avec `cacheRetention: 'none'`.

**Les secours qui savent moins.** Un secours qui ne sait pas faire, d'après le catalogue, ce que
fait le modèle de son niveau, ou ce dont une tâche de ce niveau a besoin
(`NeedsAbilities`), se signale : à côté de lui dans l'onglet « Modèles », parmi les
avertissements après chaque enregistrement, et à l'importation. Ce n'est qu'un avertissement ; un
modèle absent du catalogue ne se juge pas.

## La déclaration de l'application

Ce qu'une application déclare à Synapse tient en un fichier JSON de réglages, livré avec son code
et nommé sous `synapse.declaration` : ses niveaux, le niveau de chaque usage et de chaque
étage, ses limites (`ceilings`, `rounds`, `purposes.<usage>.searches`), le réglage de ses outils
(`tools`), ses modèles et leurs prix. Le fichier YAML du paquet ne garde que le branchement : les
plateformes, les outils communs (`common_tools`), les services. Chaque usage du code s'y écrit sous
`purposes`, même vide (`"chat": {}`).

```yaml
# config/packages/synapse.yaml
synapse:
    declaration: '%kernel.project_dir%/config/synapse/settings.json'
```

- `synapse:declaration:check` juge le fichier contre le code et sort en erreur sur la moindre
  faute : un usage du code absent de la déclaration, ou l'inverse ; un niveau que le code ou
  les réglages nomment sans qu'il soit déclaré ; un niveau dont un modèle n'est pas déclaré ;
  un outil réglé que l'application ne propose pas ; et tout ce qui empêcherait le fichier de
  s'enregistrer. Les secours qui savent moins s'impriment en avertissement. À mettre dans les
  contrôles d'avant l'envoi.
- `synapse:settings:import --add-missing` est la mise en ligne : il applique la déclaration à la
  version en cours sans rien écraser de ce qui a été réglé à l'écran, et ne crée une version que si
  quelque chose s'ajoute, en disant quoi. La règle : une clé du fichier s'ajoute quand la version en
  cours ne l'a pas, ou la laisse nulle, et qu'aucune version passée ne lui a donné de valeur — ce
  qu'on a retiré à la main ne revient pas ; une valeur déjà là ne change jamais, sauf les secours
  d'un niveau ou d'une tâche, qui s'allongent quand le fichier garde le même modèle, commence
  par les mêmes secours, et que seules des importations ont changé cette liste. Une importation se
  reconnaît à son auteur, qui commence par `console:` (celui que la commande donne quand
  `--author` n'est pas dit).

## Les limites

Une application ne tient plus son propre compte de dépense ni ses propres limites : elle les
déclare sous `ceilings` (dans sa déclaration ou à l'écran), et Synapse les fait respecter.

```json
"ceilings": {
    "daily": 2.0,
    "purposes": {"note_care": 0.5},
    "reserve": {"amount": 0.4, "purposes": ["urgent"], "stages": {"wake": ["evening"]}},
    "accounts": {"daily": 0.5, "monthly": 8.0, "purposes": {"wake": 0.2}},
    "gestures": {"check_note": {"max": 3}, "write_note": {"max": 10, "hours": 24}},
    "person_hourly": 60
}
```

- **Une estimation avant l'appel.** `Gateway::ESTIMATE` (un nombre dans la monnaie des plafonds,
  ou une `Money`) dit ce que l'appel peut coûter au plus : il est refusé quand le déjà dépensé plus
  cette somme atteint un plafond. Sans elle, seul le déjà dépensé compte, comme avant. Pour renoncer
  avant de préparer son travail, une tâche demande `Ceilings::affords($purpose, $estimate,
  $account, $stage)` : la même question, sans appel ni écriture au journal.
- **La réserve.** `ceilings.reserve.amount` est gardé, sous le plafond du jour, pour les usages de
  `purposes` et les étages de `stages` : les autres s'arrêtent à `daily - amount`, eux vont jusqu'à
  `daily`. Sans plafond du jour, la réserve est refusée.
- **Le plafond de chaque personne.** `ceilings.accounts.daily` borne ce qu'une seule personne
  dépense par jour, tous usages ensemble, et `ceilings.accounts.purposes.<usage>` ce qu'elle dépense
  pour un usage. `ceilings.accounts.monthly` borne ce qu'elle dépense par mois, tous usages
  ensemble ; le mois recommence le 1er à minuit, dans le fuseau de l'horloge. Changer la monnaie
  des plafonds fait repartir ces comptes de zéro : seuls comptent les appels écrits dans la nouvelle. Un
  travail suivi qu'arrête le plafond du mois est remis au lendemain, chaque jour jusqu'au 1er, ou
  jusqu'à ce que le plafond soit relevé. Chaque personne a les
  siens, et ce qu'une autre a dépensé n'y compte pas. Ils jouent
  pour tout appel qui nomme son compte, ou dont l'application donne le compte (`ActingAccount`),
  avec la même estimation que les autres plafonds. `Ceilings::refusal()` dit lequel refuserait un
  appel (`CeilingReached`, ou nul), et `Gateway::estimate($purpose, $usage, $context)` ce que des
  tokens coûteraient avec le modèle que l'appel prendrait. `ceilings.urgent` reste accepté pour
  les réglages qui le portent déjà : aucun réveil ne le lit plus.
- **L'appel coupé.** Un appel parti puis coupé par le délai d'attente a pu être facturé : il
  s'écrit au journal comme interrompu, à son estimation, sinon au prix de tout ce qu'il pouvait
  écrire (son plafond d'écriture), et les plafonds le voient. Une connexion qui n'a pas abouti ne
  coûte rien.
- **Les gestes comptés.** `ceilings.gestures.<nom>` borne un geste à `max` fois par personne, sur
  le jour (minuit dans le fuseau de l'application) ou sur `hours` heures glissantes. Un outil de
  l'assistant de ce nom se refuse au-delà, et le modèle l'apprend. Un geste que l'application fait
  sans l'assistant passe par le service `GestureQuota` : `allows($nom, $compte)` avant,
  `record($nom, $compte)` après, ou `take($nom, $compte)` pour les deux ; `count()` et `left()`
  disent où il en est. La page « Limites » montre l'outil qui porte ce nom, sinon le nom lui-même ;
  `synapse.gesture_names` (`facts_person_changes: Ce que je sais de toi, corrigé`) passe avant, y
  compris pour les gestes que le paquet compte seul (`facts_person_changes`, `leave_question`).
- **Lire la dépense.** `Ceilings::spentToday(?$purpose, ?$account)` rend ce qui est dépensé
  aujourd'hui, en tout, par usage, par personne ou les deux ;
  `Ceilings::spentThisMonth($account)`, ce qu'une personne a dépensé depuis le 1er ; `CallLog::breakdown()` regroupe par
  jour, usage, compte ou modèle. Un appel que la porte ne voit pas peut s'écrire par
  `CallLog::record()`, mais tout ce qui passe par l'IA passe désormais par la porte.
- **Pour quel compte l'application agit.** Un service de l'application qui implémente
  `ActingAccount` (`actingId(): ?string`) donne son compte à tout appel qui n'en dit pas : la porte,
  la recherche sur internet et les gestes comptés le prennent. Un compte donné par l'appel passe
  avant. Le frein d'une personne (`person_hourly`) joue alors sans que chaque appel la nomme.
- **Les recherches d'une réponse.** `purposes.<usage>.searches` vaut pour toute la réponse (son
  `run`) : ce que ses appels du même usage ont déjà cherché s'en retire, un appel peut demander
  moins (`Gateway::MAX_SEARCHES`), jamais plus, et celui qui n'en a plus part sans chercher.
  Claude borne chaque appel ; Gemini ne sait pas le faire, mais ne cherche plus une fois la borne
  atteinte.

`synapse:declaration:check` refuse une réserve sans plafond du jour, plus grande que lui, ou qui
nomme un usage ou un étage que le code ne déclare pas. La page « Limites » montre la dépense du jour
face au plafond et à la réserve, celle de chaque usage qui a son plafond, celle de chaque personne
sur le mois (et sur le jour quand un plafond la borne), et chaque geste compté, par personne. Le
plafond du mois s'y règle ; chaque personne voit la part qu'elle a prise du sien sur « Ma
consommation ».

## Les outils

Un outil de l'application est une classe marquée `#[AsTool]` de Symfony AI : le paquet la trouve
seul. Il dit qui peut s'en servir — un droit, ou `#[ToolPermission(ToolPermission::ANYONE)]` s'il
est ouvert à tous ; un outil qui ne dit rien empêche l'application de démarrer, tant qu'elle laisse
au paquet le soin des droits. Ses champs se décrivent au modèle par la fabrique de l'application
(`ai.tool_factory`, celle de `symfony/ai-bundle`) quand elle existe : un champ peut alors prendre ses
choix d'un service, par `#[Schema(provider: …)]`. Il peut aussi dire qu'il change quelque chose ou
qu'il clôt la réponse :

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

Chaque geste en attente (`PendingGesture`) dit l'appel (`call`, `id()`), ce qu'il fait en mots
simples (`description`), le nom de l'outil (`tool`) et pourquoi l'accord est demandé (`reason`,
`Agent\GestureReason`) : `consent` quand la personne a réglé l'outil sur « Toujours demander »,
`outside` quand c'est le texte venu du dehors qui le fait attendre, `gesture` pour la règle de départ
ou `Approvals`, `rehearsal` quand la réponse se répète.

`resume()` demande la réponse elle-même. Quand la décision de la personne arrive par une autre
requête — la réponse s'est faite dans un worker, hors d'un fil de discussion —, le service
`Conversation\HeldAnswers` la garde entre les deux :

```php
// dans le worker, la réponse arrêtée sur des gestes :
$held->hold($answer, $cle, $compte);

// plus tard, pour montrer ce qui attend :
$held->pending($cle, $compte);              // list<PendingGesture>

// à la décision :
$answer = $held->take($cle, $compte);       // nul après la première prise
if (null !== $answer) {
    $answer = $assistant->resume($answer, $decisions);
}

$held->drop($cle);                          // la personne a laissé tomber
```

Tout ce qu'il faut à `resume()` se garde : la conversation entière (consigne, appels d'outils, leurs
réponses, ce que le modèle a pensé avant eux et ses signatures), la conversation telle qu'elle a été
confiée, l'usage, le contexte de l'appel (`CallContext` entier), les capacités, les outils permis et
les gestes en attente. Une réponse gardée ne se prend qu'une fois : `take()` l'efface par une
écriture conditionnelle, et un second appel, même au même instant, rend nul. Elle ne se prend, et
ses gestes ne se lisent, que pour le compte donné à `hold()` (nul pour nul). Elle expire après
24 heures (`synapse.held_answers.hours`) ; les réponses expirées s'oublient quand une autre se
garde. Une réponse qui n'attend l'accord de personne ne se garde pas (`\LogicException`). La même
clé remplace la réponse gardée avant. Elles se rangent dans la table `synapse_held_answer` ; une
application qui les tient ailleurs nomme son service sous `synapse.held_answers.store` (interface
`HeldAnswerStore` : `hold`, `find`, `take`, `drop`, `dropExpired`) ; pour ses tests,
`Testing\InMemoryHeldAnswerStore`.

Aucun outil du paquet n'est proposé au modèle sans être demandé : l'application nomme ceux
qu'elle veut sous `common_tools`, dans `config/packages/synapse.yaml`.

```yaml
synapse:
    common_tools: [ask_person, read_attachment, report_missing]
```

Certains demandent en plus leur appui, sans quoi l'application ne démarre pas : `read_guide` le
dossier des fiches (`guides`), `generate_image` l'usage qui dessine (`image_purpose`, de rôle
`image`) et un service `ImageStore` — il range l'image et rend l'adresse où la personne de la
conversation la voit, que l'application sert à elle seule ; la fenêtre la montre alors en grand dans
la réponse, avec la mention « Image créée par une IA » —, `find_free_slots` un service `BusyTimes` (heures ouvrées sous
`working_hours`). `tool_permissions` donne le droit qu'un outil du paquet demande.

Une application qui a plusieurs endroits — l'assistant d'un projet, la lecture des mails, le
serveur MCP — place chaque outil sous `tool_places`, et rend `ToolPlaces::in('endroit')` depuis
`ChatSetup::tools()`. Un outil placé nulle part, ou un nom qui n'est celui d'aucun outil, empêche
l'application de démarrer ; l'endroit `mcp` est celui du serveur MCP.

```yaml
    tool_places:
      search_people: [assistant_projet, assistant_espace, mcp]
      report_missing: [assistant_projet]
```

Dans la page « Outils et options », les outils se rangent sous les groupes que l'application nomme.
Un outil d'aucun groupe va sous « Autres outils », et un nom inconnu ne gêne rien. Un outil s'y lit
sous le nom que rend `Labeled::label()`, sinon sous le `title` de son `#[McpTool]`, sinon sous son nom
technique rendu lisible.

```yaml
    tool_groups:
      Clients: [search_people, read_file]
      Réparations: [assign_repair, set_due]
```

Un outil qui lève ne montre jamais son message au modèle, à l'assistant comme au serveur MCP : le
modèle lit en français qu'une panne a eu lieu et qu'il ne doit pas prétendre que c'est fait, et le
détail va au journal de l'application. Une exception écrite pour être lue — une fiche
introuvable — implémente `ArnaudMoncondhuy\Synapse\ToldFailure` : son message est redit tel quel,
derrière « Rien n'a été fait », et se lève donc avant toute écriture. Un droit manquant, un
paramètre refusé ou un service injoignable ont chacun leur phrase.

Un outil qui rapporte un texte qu'il n'a pas écrit — un mail, une page, une note d'un tiers — le
rend dans un `ArnaudMoncondhuy\Synapse\Agent\OutsideText` : le modèle le reçoit dans un cadre
dont les marques portent un aléa neuf, que le texte ne peut donc pas fermer, sans ses caractères
invisibles, derrière la phrase qui dit que c'est une donnée, et sans ses secrets, ses courriels ni
ses numéros de téléphone — sauf quand l'outil en a besoin pour son travail
(`new OutsideText($text, $intro, contacts: true)`) ; les secrets ne passent jamais. Une application qui écrit elle-même
sa question au modèle prend le même cadre avec `ArnaudMoncondhuy\Synapse\Fence::draw()`, qui
donne `wrap()` pour le texte et `rule()` pour la consigne.

```php
public function __invoke(string $id): OutsideText
{
    $mail = $this->mails->get($id);

    return new OutsideText($mail->text, 'Voici le mail de '.$mail->sender.'.');
}
```

Une réponse qui a lu un tel texte — ou qui peut chercher sur internet — ne change plus rien sans
l'accord de la personne : tout outil qui n'est pas déclaré en lecture seule
(`effectHints: new ToolEffectHints(readOnlyHint: true)`) attend son accord, comme un geste. Un
outil qui ne fait que lire se déclare donc ainsi, pour ne pas demander d'accord inutile. Les
outils du paquet qui écrivent sans rien changer de ce que l'application garde — le signalement de
ce qui manque, l'image créée — restent permis (`Agent\LeavesNoTrace`).

Un paramètre que le modèle ne doit pas choisir — la personne, le sujet du fil, le fil — se marque
`#[FromContext(FromContext::SUBJECT)]` (ou `ACCOUNT`, `CONVERSATION`) : le modèle ne le voit pas
dans la description de l'outil, et il est rempli au moment de l'appel, par-dessus ce que le
modèle aurait donné. Sans cette valeur — un fil sans sujet —, l'outil ne s'exécute pas et le
modèle apprend pourquoi. Le serveur MCP fait de même, avec la personne du jeton.

```php
public function __invoke(string $topic, #[FromContext(FromContext::SUBJECT)] string $subject): string
```

Un tour exécute au plus 10 outils, et une réponse propose au plus 10 gestes : le modèle apprend
dans la réponse de chaque appel en trop qu'il n'a pas été fait.

Le nombre d'allers-retours (`rounds`) et le plafond par réponse (`ceilings.answer`) sont des
réglages en base.

### Les calculs en Python

L'outil `run_code` fait exécuter un programme Python que le modèle écrit : un tableau à résumer, un
graphique, un tableur, un long calcul, un calcul à relire. Une addition ou une durée se passent de
lui, et sa description le dit au modèle. Le programme tourne dans un conteneur à part, sans réseau, qui n'exécute qu'un programme à la fois et n'en garde rien. L'application le pose
à côté d'elle, et partage avec lui le dossier d'une prise :

```yaml
# compose.yaml de l'application
services:
    code-sandbox:
        extends:
            file: vendor/arnaudmoncondhuy/synapse/sandbox/compose.yaml
            service: code-sandbox
        security_opt:
            - seccomp:vendor/arnaudmoncondhuy/synapse/sandbox/seccomp.json
    app:
        volumes:
            - code-sandbox:/run/code-sandbox:ro
volumes:
    code-sandbox:
```

`vendor/` doit être là avant : `composer install` d'abord. Le profil `seccomp.json` ferme au programme
toute prise réseau ; sans lui, le service refuse de démarrer. Il ne vaut que pour un serveur
x86-64.

**En production**, un serveur qui ne reçoit qu'un compose et des images n'a pas `vendor/`, et `extends`
n'y marche pas. La pipeline construit et publie l'image du bac à sable avec celle de l'application
(`docker build vendor/arnaudmoncondhuy/synapse/sandbox`), et livre `seccomp.json` à côté du compose :
c'est `docker compose` qui le lit, sur la machine où il se lance, depuis le dossier du compose. Le
service y reprend les réglages de `sandbox/compose.yaml`, sans en ôter un, avec `image:` à la place de
`build:` :

```yaml
# compose.yaml du serveur
services:
    code-sandbox:
        image: registre.exemple.fr/atelier/code-sandbox:1.4.0
        restart: unless-stopped
        stop_signal: SIGKILL
        network_mode: none
        read_only: true
        volumes: ["code-sandbox:/run/code-sandbox"]
        tmpfs: ["/tmp:size=64m,nr_inodes=1000,mode=1777"]
        cap_drop: [ALL]
        cap_add: [SETUID, SETGID]
        security_opt: ["no-new-privileges:true", "seccomp:seccomp.json"]
        ipc: none
        sysctls:
            kernel.shmmni: 0
            kernel.msgmni: 0
            kernel.sem: "0 0 0 0"
            fs.mqueue.queues_max: 0
            net.ipv4.tcp_max_tw_buckets: 0
        mem_limit: 512m
        memswap_limit: 512m
        cpus: 1
        pids_limit: 32
        ulimits: {core: 1}
    app:
        image: registre.exemple.fr/atelier/app:1.4.0
        volumes: ["code-sandbox:/run/code-sandbox:ro"]
    worker:
        image: registre.exemple.fr/atelier/app:1.4.0
        volumes: ["code-sandbox:/run/code-sandbox:ro"]
volumes:
    code-sandbox:
```

L'image, le profil et ces réglages se remettent à jour avec le paquet.

```yaml
# config/packages/synapse.yaml
synapse:
    common_tools: [run_code]                     # avec ceux déjà demandés
    code_sandbox: /run/code-sandbox/socket       # sans cette adresse, l'outil ne se présente pas
```

Tout service qui fait répondre l'assistant reçoit le volume, le worker compris, et lui seul : qui a
ce volume peut faire exécuter du code. L'option « Les calculs en Python » (`features.run_code`) coupe
l'outil ou le laisse au choix de chacun, et `synapse:doctor` y fait tourner un petit programme tant
qu'elle n'est pas coupée. Une application qui place ses outils (`tool_places`) place aussi celui-ci.

**Ce que le programme reçoit.** Le modèle nomme les fichiers de la conversation à poser à côté du
programme : ceux que la personne a joints ou cités, et ceux qu'un calcul d'avant a faits. Il ne les
nomme bien que s'il sait ce qu'ils contiennent : pour un tableau CSV, l'admettre
(`synapse.chat.files.types: ['text/*']`) et le faire lire (`synapse.file_text.chat: true`).

**Ce que le modèle lit.** Ce que le programme a affiché (20 000 caractères au plus), la fin de ses
erreurs, pourquoi il s'est arrêté, et le nom des fichiers produits. C'est un texte venu du dehors
quand le programme a reçu un fichier, ou quand la réponse avait déjà lu un texte venu du dehors : la
suite attend alors l'accord de la personne, comme après une page ou un mail. Un calcul fait sur les
seuls mots de la conversation ne change rien à la suite. Un bac à sable arrêté ou trop occupé est
une panne ordinaire : le modèle l'apprend en une phrase et répond sans lui.

**Ce que la personne voit.** Une ligne « Calcul en Python » s'ouvre sur le programme et son résultat.
Une image produite s'affiche avec la réponse, tout autre fichier s'y télécharge (un SVG aussi). Ils se
rangent parmi les pièces jointes de la conversation, et partent avec elle. Dans l'API, le programme
et son résultat sont dans `trace`, les fichiers dans `files` ; dans le code, sur le message de
l'outil (`ConversationMessage::files()`). Une application qui appelle `Assistant` hors d'une
conversation lit les fichiers dans les métadonnées de ce message, sous `ComputedResult::FILES`.

**Ses limites.**

- Dix secondes par programme, et 35 au plus en comptant la file : une réponse peut donc attendre
  jusque-là. `rounds` borne les passages d'une réponse, et `ceilings.gestures.run_code` ceux d'une
  personne.
- `numpy`, `openpyxl` et `matplotlib` ; ni `pandas`, ni internet. 5 Mo et 10 fichiers à l'entrée
  comme à la sortie.
- Le modèle ne voit pas l'image qu'il a dessinée, seulement son nom : un graphique mal cadré lui
  échappe.
- Dans un réveil, une tâche, un aide ou un appel par le serveur MCP, les fichiers produits ne se
  gardent pas ; le modèle le lit.
- Ce que le programme tire d'un fichier passe par le même masque que tout texte du dehors
  (`SecretMask`). Dans un tableau, le modèle lit « ••• » à la place d'une cellule qui ressemble à un
  secret : une colonne dont l'en-tête en nomme un (« code » seul compris), ou une référence d'au moins
  six signes qui mêle lettres et chiffres. Le programme, lui, calcule sur le fichier entier.
  Un programme qui affiche une colonne sans son en-tête, ou qui transforme une valeur, peut montrer au
  modèle un secret que le masque aurait caché.

### Les pages web lues dans un navigateur

La recherche trouve une page, l'outil `browse_web` la vérifie : il ouvre une vraie page dans un
Chromium à part, comme une personne la verrait, y choisit un jour ou un onglet, et rend ce qu'elle
affiche aujourd'hui (des séances, un horaire, un prix, une disponibilité). L'application pose à côté
d'elle le navigateur et son relais, qui seul sort vers internet et refuse toute adresse privée :

```yaml
# compose.yaml de l'application, là où elle a le paquet dans vendor/
services:
    browser:
        extends:
            file: vendor/arnaudmoncondhuy/synapse/browser/compose.yaml
            service: browser
        security_opt:
            - seccomp:vendor/arnaudmoncondhuy/synapse/browser/seccomp.json
    browser-relay:
        extends:
            file: vendor/arnaudmoncondhuy/synapse/browser/compose.yaml
            service: browser-relay
    app:
        volumes:
            - browser:/run/browser:ro
volumes:
    browser:
    browser-relay:
networks:
    browser-internet:
```

**En production**, un serveur ne reçoit d'ordinaire que le compose et des images : rien n'y trouve
`vendor/`. La chaîne de livraison construit alors les deux images, et le compose du serveur recopie
les réglages de `browser/compose.yaml` avec `image:` à la place de `extends`. Ces réglages ferment le
navigateur : ils se recopient tous, et se relisent à chaque version du paquet.

```bash
docker build --target browser -t registre.exemple.fr/atelier/browser:1.4 vendor/arnaudmoncondhuy/synapse/browser
docker build --target relay -t registre.exemple.fr/atelier/browser-relay:1.4 vendor/arnaudmoncondhuy/synapse/browser
```

```yaml
# compose.yaml du serveur, avec browser-seccomp.json posé à côté de lui
services:
    browser:
        image: registre.exemple.fr/atelier/browser:1.4
        restart: unless-stopped
        stop_signal: SIGKILL
        depends_on: [browser-relay]
        network_mode: none
        read_only: true
        volumes:
            - browser:/run/browser
            - browser-relay:/run/browser-relay:ro
        tmpfs: ['/tmp:size=256m,mode=1777']
        environment: {TZ: Europe/Paris}
        cap_drop: [ALL]
        cap_add: [SETUID, SETGID]
        security_opt: ['no-new-privileges:true', 'seccomp:browser-seccomp.json']
        ipc: none
        sysctls: {fs.mqueue.queues_max: 0}
        mem_limit: 1g
        memswap_limit: 1g
        cpus: 2
        pids_limit: 200
        ulimits: {core: 1}
    browser-relay:
        image: registre.exemple.fr/atelier/browser-relay:1.4
        restart: unless-stopped
        stop_signal: SIGKILL
        networks: [browser-internet]
        read_only: true
        volumes:
            - browser-relay:/run/browser-relay
            - /proc/1/net/fib_trie:/host/fib_trie:ro
        cap_drop: [ALL]
        security_opt: ['no-new-privileges:true']
        mem_limit: 128m
        memswap_limit: 128m
        cpus: 1
        pids_limit: 32
volumes:
    browser:
    browser-relay:
networks:
    browser-internet:
```

Le profil `browser/seccomp.json` se livre avec le compose, sous le nom que `security_opt` lui donne :
Docker le lit sur le serveur, pas dans l'image, et sans lui Chromium ne démarre pas. Il ne vaut que pour
un serveur x86-64. L'application reçoit le volume `browser` comme dans le premier exemple.

```yaml
# config/packages/synapse.yaml
synapse:
    common_tools: [search_web, browse_web]    # avec ceux déjà demandés
    browser: /run/browser/socket              # sans cette adresse, l'outil ne se présente pas
    browsing_purpose: assistant.lecture       # l'usage de l'assistant de lecture, d'un rôle de texte
```

Tout service qui fait répondre l'assistant reçoit le volume `browser`, le worker compris, et lui seul.
L'option « La lecture de pages web » (`features.browse_web`) coupe l'outil ou le laisse au choix de
chacun, et `synapse:doctor` demande au navigateur s'il est prêt tant qu'elle n'est pas coupée. Une
application qui place ses outils (`tool_places`) place aussi celui-ci. Il ne se présente qu'à une
réponse qui peut chercher sur internet (`ChatSetup::capabilities()`), et jamais par le serveur MCP. Une
tâche ou un travail suivi le reçoit quand l'application offre aussi `search_web`.

**Qui lit la page.** Un assistant de lecture, à part. Une page trompeuse peut demander de « toucher
les lettres de votre nom » ou d'ouvrir une adresse qui le porte, et aucun filtre d'adresses n'arrête
cela : celui qui lit ne sait donc rien de la personne. Il reçoit la question, l'adresse de départ, la
date et l'heure, et ce que les pages affichent, sous une consigne écrite par le paquet et le rappel des
protections (`synapse.safeguards`, où une application ne met donc rien de privé). Il n'a que trois
outils : toucher un élément par son numéro, faire défiler, revenir au départ. L'assistant ne lit que son
compte rendu (2 000 caractères au plus), avec l'heure et l'adresse, comme un texte venu du dehors.

**Ce qui peut partir.** La question passe le contrôle des mots d'une recherche (voir « La recherche
qui ne reçoit que ses propres mots »). L'adresse doit être, au caractère près, celle d'une page trouvée
par cette réponse, d'une source ou d'une page déjà citée dans la conversation, ou d'un message de la
personne ; elle est refusée si elle porte un secret reconnaissable (`SecretMask`), un courriel ou un nom
privé (`PrivateNames`). Un choix proposé par `ask_person` et repris tel quel n'autorise aucune adresse :
l'assistant en a écrit les mots.

**Ce que la personne voit.** Pendant la lecture, chaque étape à sa place habituelle (« Ouvre
cinema.exemple.fr », « Choisit « samedi » »). Ensuite une ligne « Lecture d'une page web » s'ouvre sur
ces étapes, la dernière image de la page, à agrandir, et « Ouvrir la page (cinema.exemple.fr) », avec le nom
du site d'arrivée : un lien peut mener ailleurs sous le même titre. L'image se range parmi les pièces
jointes de la conversation, et part avec elle. Une application qui dessine ses écrans lit la
même chose dans l'API, sur la ligne de `trace` : `page` porte `steps`, `url` (nulle si elle n'est pas
sûre), `title` et `image` (nulle si le site a refusé) ; tout y est du texte à échapper. Dans le code,
c'est sur le message de l'outil (`ConversationMessage::PAGE` et `files()`), et hors d'une conversation
dans ses métadonnées (`ReadPage::DETAILS`, `ComputedResult::FILES`).

**Ce qui la borne.** L'usage de `browsing_purpose` a ses réglages comme les autres : son modèle, ses
allers-retours (`purposes.<usage>.rounds`, autant de pages ou d'écrans lus) et son plafond par lecture
(`purposes.<usage>.answer`). `ceilings.gestures.browse_web` borne les lectures d'une personne. Une séance
dure cinq minutes au plus, et le navigateur n'en tient qu'une à la fois : une seconde lecture demandée
en même temps attend deux secondes, puis se dit impossible.

**L'entretien.** Chaque semaine, `browser/update.sh` pose la version du jour de Chromium dans le
Dockerfile, puis `browser/tests/check.py` rejoue les essais du navigateur, attaques comprises. Une
version ancienne de Chromium est le premier risque de ce service : une application qui ne suit pas les
versions du paquet construit ses images depuis sa propre copie de `browser/`, tenue de la même façon.

**Ses limites.**

- Un site peut refuser les visites automatiques. L'outil le dit et ne se déguise pas : l'assistant
  cherche une autre source, ou donne le lien à la personne.
- L'assistant de lecture a pour consigne de ne rien acheter, réserver ni mettre au panier. Ce n'est
  pas un verrou. Rien ne se tape au clavier, aucun compte n'est connecté, et la séance s'efface à la
  fin : une commande ne peut pas aboutir. Un bouton qui agit d'un seul toucher, sans compte (voter,
  retenir une place quelques minutes), pourrait l'être.
- Une page trompeuse peut encore apprendre la question elle-même, et mentir dans ce qu'elle affiche. Le
  compte rendu vaut ce que vaut la page : son adresse et son heure sont là pour le vérifier.
- Le site voit l'adresse du serveur, pas celle de la personne : une page qui dépend du lieu ou d'un
  compte n'affiche pas ce qu'elle verrait.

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

`$chat->stop($thread)` demande l'arrêt de la réponse en cours, depuis une autre requête : elle
s'arrête à son prochain pas, garde ce qui était fait et le texte déjà écrit, et finit par
`Ending::Stopped`. `$chat->retry($thread)` refait la réponse au dernier message de la personne.
La fenêtre de discussion s'en sert pour ses boutons « Arrêter » et « Réessayer », suit une réponse
qui se fait pendant qu'on rouvre la page, et annonce `synapse:answered` sur `window` à la fin de
chaque réponse (`conversation`, `ending`, `made` : le nombre d'appels d'outils faits), pour la page
qui veut se remettre à jour.

Deux enveloppes se posent sur le client HTTP **propre à la plateforme** (pas sur celui de toute
l'application) : `StalledCallRelauncher` relance un appel resté muet, `PulsingHttpClient` fait battre
le service `Pulse`, que `LiveAnswer::of(..., pulse: $pulse)` transforme en signe de vie pour le
navigateur pendant un long silence.

`summary_purpose` nomme l'usage qui résume les fils trop longs ; sans lui, leur début n'est plus
montré au modèle.

`title_purpose` nomme l'usage qui écrit le titre des fils ; sans lui, un fil porte le début de son
premier message, « Bonjour » le plus souvent. Un modèle léger suffit :

```yaml
synapse:
    title_purpose: titre    # la valeur d'un usage de l'application
```

- **Après la réponse.** Le titre s'écrit quand la page ou la commande qui a répondu se termine, ou, dans
  un worker, une fois le message acquitté. Il se lit donc à l'affichage suivant de la page, ou de la
  liste des fils. En production, la personne ne l'attend pas, si le serveur sait rendre la réponse
  avant la fin du travail (PHP-FPM, FrankenPHP, LiteSpeed). En mode debug, le lanceur ordinaire de
  Symfony garde la connexion ouverte jusqu'au bout : la page n'y finit de se charger qu'une fois le
  titre écrit.
- **Seul le début part.** Le modèle lit les trois premiers échanges, chaque message coupé, sans les
  textes du dehors qu'un message encadre (une réponse de l'assistant peut en citer un passage), et
  sans leurs secrets, qui ne se lisent pas non plus dans le titre. Ce que `ChatPreparation` change à
  un message n'y joue pas.
- **Pendant les trois premiers échanges** : un petit appel après chaque réponse, refaite comprise. Le
  modèle garde le titre qu'il a déjà donné s'il convient encore.
- **Sous les plafonds.** Chaque titre compte dans le frein d'une personne (`ceilings.person_hourly`) : le
  relever s'il est taillé au plus juste. Un plafond pour cet usage (`ceilings.purposes`) borne sa
  dépense, surtout quand des visiteurs sans compte discutent.
- **Jamais à la place d'un titre choisi** : renommé par la personne, donné par l'application
  (`Chat::openTitled()`, `Chat::rename()`), ou d'un fil d'avant dont on ne sait pas d'où il vient.
- **Un échec ne coûte rien** : panne, plafond atteint, ou fil qui ne dit encore rien, le fil garde le
  titre qu'il avait, et le journal de l'application le note sans rien citer du fil.
- **Les fils sans compte** en ont un aussi. L'appel se range sous l'usage nommé, avec le compte et le
  sujet du fil, et le nom du travail qui a donné la réponse.

`$chat->retitle($fil)` en écrit un tout de suite : pour un fil d'avant ce réglage, pour une réponse que
l'application a posée elle-même (`Chat::post()`), ou derrière un worker lancé avec `--concurrency`, qui
répond dans un autre processus et n'écrit pas de titre. Il n'a pas la limite des trois échanges : ne
pas l'appeler à chaque réponse. Un titre choisi y reste aussi, et `$fil->titleSource` dit d'où vient
celui d'un fil (`message`, `model` ou `chosen`).

### La réponse faite ailleurs

Quand seul un worker a les clés des fournisseurs, la discussion répond par lui. L'application
nomme sa file :

```yaml
synapse:
    answer_queue: messenger   # ou le service d'une AnswerQueue de l'application

framework:
    messenger:
        routing:
            ArnaudMoncondhuy\Synapse\Bridge\Messenger\AnswerInBackground: async
```

La fenêtre de discussion et l'API mobile gardent alors le message pendant la requête, confient la
réponse (`Chat::sayLater()`, `decideLater()`, `retryLater()`, qui rendent une `AnswerRequest`), et
suivent le fil jusqu'à ce qu'elle y soit écrite (`Chat::follow()`) : le navigateur et le téléphone
reçoivent les mêmes événements qu'en direct — l'étape en cours, dont « Votre message attend sa
réponse » (`Chat::WAITING`), le texte à mesure qu'il s'écrit, puis `done`. Le bouton « Arrêter » joue aussi
avant que le worker ne commence. Dans le worker, `AnswerInBackgroundHandler` appelle
`Chat::answerQueued()` : la réponse a les droits du compte du fil, tels que l'application les prête
(`LendsRights`, gestes et accords compris, `CallContext::$away`), et l'écrit dans le fil à mesure.

Pendant qu'il s'écrit, le texte se range sur le message de la personne, deux à trois fois par
seconde (`ConversationMessage::writing()`), et s'en va quand la réponse est dans le fil. C'est celui
que la réponse donnée en direct montrerait, sans le brouillon de réflexion du modèle ; la fin,
nettoyée, le remplace. Un morceau `Text::$fresh` — `"fresh": true` dans l'événement `text` — remplace
tout le texte reçu avant lui au lieu de s'y ajouter : la réponse a recommencé après la perte de son
worker, ou sa fin nettoyée diffère de ce qui s'était montré.

Une réponse qui échoue ne se rejoue pas — un outil a pu agir — : le fil garde la phrase à montrer
(colonne `failure` de `synapse_conversation`), que le suivi rend en `error`, et le message suivant
l'efface. L'API mobile la donne aussi dans un fil (`failure`), avec l'étape en cours (`doing`).
Une demande de réponse ne porte que l'identifiant du fil et la façon de répondre. Une seconde
réponse demandée pendant qu'une autre se fait est refusée (`AnswerFailed::BUSY`, 409), sauf là où
l'application l'accepte (voir « Écrire pendant une réponse »). Pour ses tests, une application prend
`Testing\InMemoryAnswerQueue`.

### L'application qui répond elle-même

Une `AnswerQueue` de l'application peut donner la réponse sans le moteur du paquet
(`answerQueued()`), en disant elle-même où elle en est :

```php
$fil = $chat->find($demande->conversation, $compte);

if (!$chat->working($demande, 'Je regarde ton agenda')) {
    return $chat->answered($demande);   // un arrêt est demandé, ou la réponse est déjà finie
}

$chat->post($fil, $texte, $donnees, $id, spoken: $phrase, during: $demande);
$chat->answered($demande);              // qui suit le fil reçoit la réponse
$chat->keepVoice($fil, $id, $son, during: $demande);
```

- `working($demande, $etape)` dit l'étape en cours et relance le délai au bout duquel une réponse
  passe pour perdue (`Chat::GONE_AFTER`, dix minutes). Elle n'écrit jamais par-dessus une demande
  d'arrêt : elle rend alors faux, comme quand la réponse est déjà finie. Un troisième argument donne le
  texte écrit jusqu'ici, en entier et déjà nettoyé : la page le voit arriver. Chaque appel écrit en
  base : le donner deux ou trois fois par seconde, pas à chaque mot.
- `stopRequested($demande)` dit si la personne a demandé l'arrêt.
- `answered($demande)` dit la réponse finie ; dite deux fois, elle ne touche à rien. Une réponse
  manquée se dit par `failed($demande, $phrase)`.
- `post()` et `keepVoice()` refusent d'ordinaire pendant qu'une réponse se fait ; `during` leur dit
  que c'est celle-là. `spoken` range la phrase à dire avec le message, et `done` la redonne. Le
  message se pose avant `answered()` ; la voix peut suivre.

### Écrire pendant une réponse

```yaml
synapse:
    answer_queue: messenger
    chat:
        while_answering: true   # faux par défaut ; refusé au démarrage sans answer_queue
```

La personne peut alors écrire pendant qu'une réponse se fait — par `Chat::sayLater()`, l'API et la
fenêtre, dont le bouton d'envoi reste à côté de « Arrêter ». Le message se garde à la suite et sa
réponse est confiée à la file aussitôt.

**Comment `follow()` reconnaît la bonne réponse** : `AnswerRequest::$message` nomme le message
auquel elle répond, et ce message porte une marque tant que sa réponse est attendue. `follow()`
attend que la marque de *son* message parte — par `answered()`, ou à la fin de `answerQueued()` —,
ou qu'elle dise un échec (`failed()`), quoi qu'il se fasse d'autre dans le fil. La réponse se range
sous le message auquel elle répond, avant ceux écrits depuis, qui se décalent : `follow()` lit ce
qui se trouve entre ce message et le suivant de la personne. Quand une réponse finit et qu'une
autre est attendue, le fil redit « Votre message attend sa réponse ». Si plus rien ne bouge dans le
fil pendant `Chat::GONE_AFTER`, le suivi rend un échec.

L'arrêt vaut pour la réponse en cours, pas pour celles qui attendent. Le moteur ne voit, pour
répondre à un message, que ce qui le précède. Une file à plusieurs workers peut commencer la seconde
réponse avant la fin de la première, qui n'y est alors pas lue : une application qui veut l'ordre
les prend une à une. Deux écritures simultanées dans un fil passent l'une après l'autre
(`Conversations::locked()`).

### Ce qui part au modèle, préparé par l'application

Une application qui déclare un service `ArnaudMoncondhuy\Synapse\Conversation\ChatPreparation`
voit passer la conversation juste avant chaque réponse, reprise et relance comprises, et rend ce
qui part : le fil gardé ne change pas. Elle garde le même nombre de messages, dans le même ordre ;
seule la consigne peut s'ajouter ou changer. `Conversation\Preparing` offre les gestes courants :

```php
public function prepare(Conversation $conversation, MessageBag $messages): MessageBag
{
    return Preparing::withContext(Preparing::historyAsData(Preparing::masked($messages)), $this->today());
}
```

`masked()` retire les secrets des messages de la personne, `historyAsData()` range ses messages
passés dans un cadre de donnée (seul le dernier dit quoi faire), `withContext()` ajoute du contexte
à la consigne. Une consigne qui change ne se relit pas dans le cache de Claude : la date du jour
convient, l'heure la ferait payer entière à chaque message.

### Les accords décidés par l'application

Une application qui déclare un service `ArnaudMoncondhuy\Synapse\Approvals` dit, pour chaque appel
d'outil, s'il attend l'accord de la personne (`needed(ApprovalQuestion)`). La question porte l'outil,
ses paramètres, s'il est un geste ou en lecture seule, si la réponse a lu un texte du dehors, ce que
le paquet aurait fait de lui-même (`usual`) et la réponse (`context`). Sa réponse remplace celle du
paquet : un geste peut se faire sans accord, un outil ordinaire en demander un, et la
carte montre alors un champ par ligne. Pendant une répétition, rien qui laisse une trace ne s'exécute, quoi qu'elle
dise.

### Le choix de chaque personne pour chaque outil

Chaque personne règle comment elle autorise chaque outil de l'assistant, outils des serveurs MCP
distants compris, par son nom tel que le modèle le voit (`budget_record_expense`) :

- `ToolConsent::Forbidden` (« Bloqué ») : l'outil n'est jamais montré au modèle, et il est
  refusé comme un outil qui n'existe pas si le modèle l'appelle quand même ;
- `ToolConsent::Ask` (« Toujours demander ») : il attend l'accord à chaque appel, même s'il ne fait que
  lire, et même si `Approvals` dit non ; un réveil, qui n'a personne à qui demander, ne le voit pas ;
- `ToolConsent::Always` (« Toujours autoriser ») : il se fait sans accord — sauf après un texte venu du
  dehors, où un outil qui n'est pas en lecture seule attend l'accord, tant que les réglages ne coupent
  pas `outside_approval` (« Les protections qui se coupent »).

Les libellés (`label()`) reprennent ceux de l'écran des connecteurs de Claude ; les valeurs gardées
restent `forbidden`, `ask` et `always`. `explain($assistant)` dit le choix en une phrase, au
tutoiement, avec le nom de l'assistant que l'application donne : `ToolConsent::Always->explain('Nestor')`
rend « Nestor s'en sert sans demander à chaque fois. », `Ask` « … demande ton accord avant chaque
utilisation. », `Forbidden` « … ne peut pas utiliser cet outil. » (« L'assistant » sans nom).

Sans choix, rien ne change : un geste, ou un outil distant que son serveur n'annonce pas en lecture
seule, attend l'accord ; les autres se font. `Approvals` reçoit le choix (`ApprovalQuestion::$consent`)
et la réponse habituelle qui en tient compte (`usual`) : l'application peut être plus prudente que
la personne, jamais moins. Les droits (`ToolAccess`, `LendsRights`), les options coupées et les
gestes comptés jouent avant, comme avant.

Le service `Agent\ToolConsents` lit et écrit ces choix, sans écran pour l'instant :

```php
$consents->choosable($compte);   // list<ChoosableTool> : tool, label, description, server, readOnly, usual, chosen, consent()
$consents->of($compte);          // array<string, ToolConsent> : ce que la personne a choisi
$consents->set($compte, 'budget_record_expense', ToolConsent::Always);   // nul rend le comportement habituel
```

Une personne ne règle que les outils que ses droits lui ouvrent — ceux de son compte quand
l'application les prête (`LendsRights`), sinon ceux de la requête —, parmi ceux que l'admin n'a
pas coupés ; `set()` refuse un autre nom (`\InvalidArgumentException`). Les choix se rangent dans la
table `synapse_tool_choice` ; une application qui les tient ailleurs nomme son service sous
`tool_choices` (interface `ToolChoices` : `of`, `choose`, `forget`) ; pour ses tests,
`Testing\InMemoryToolChoices`. Le serveur MCP de l'application ne lit pas ces choix : ils valent
pour l'assistant.

### Ce que l'application a déjà lu

Une pièce jointe peut arriver avec son texte déjà lu par l'application — la transcription d'un
vocal, le texte d'un PDF, ce que montre une photo : elle l'enveloppe dans un
`Conversation\ReadFile`.

```php
$chat->say($thread, Message::ofUser(new ReadFile(new Audio($son, 'audio/mp4', 'vocal.m4a'), $transcription)));
```

Le fichier se garde et se relit comme les autres ; le modèle reçoit le texte à sa place, sans que
le fichier soit relu, et `read_attachment` le lui redonne de même. La transcription d'un audio
part comme la parole de la personne ; le texte d'un autre fichier, qu'un autre a pu écrire, part
dans le cadre d'une donnée venue du dehors. Un vocal seul nomme le fil par ce qu'il dit.
`MessageCodec::attachments()` rend ce texte sous `read`.

### La voix gardée

La phrase qu'une réponse écrit pour être dite (`<voix>…</voix>`) se garde avec elle
(`ConversationMessage::spoken()`), à part du texte que le modèle relit. Son son se garde par
`Chat::keepVoice($fil, $message, $octets)` et se relit par `Chat::voice($fil, $message)`, comme une
pièce jointe (place `ConversationMessage::VOICE`) : la voix ne se refait pas. `spoken` range en
même temps la phrase que ce son dit, et `during` garde la voix d'une réponse que l'application
donne elle-même.

### Un fichier, une part de message

`Conversation\ChatFiles`, un service du paquet, fait d'un fichier du serveur ce que la discussion
garde et montre au modèle, hors de toute requête web :

```php
$part = $files->content('/chemin/du/vocal.m4a', 'vocal.m4a');          // Audio, en audio/mp4
$part = $files->content($chemin, 'devis.pdf', read: $texteDejaLu);     // ReadFile
$chat->say($fil, Message::ofUser('Regarde', $part));
```

Une image devient une `Image`, un PDF un `Document`, un son un `Audio`, un autre type admis un
`File`. Un fichier trop lourd ou d'un type refusé lève `Conversation\FileRefused`, dont la phrase se
montre telle quelle. Un `.m4a`, que PHP prend pour une vidéo MP4, est un son (`m4a`, `aac`, `mp4a`).

```yaml
synapse:
    chat:
        files:
            max_bytes: 52428800      # 10 Mio par défaut
            types: ['text/*']        # admis en plus ; '*/*' pour tout ; aucun par défaut
```

La fenêtre, l'API et `ChatFiles` suivent ce réglage, et `GET /reglages` annonce les vraies limites.
PHP garde les siennes (`upload_max_filesize`, `post_max_size`, `memory_limit`). Un type admis en
plus part tel quel au modèle, qui peut ne pas savoir le lire : l'application le lit d'abord
(`ReadFile`, `file_text.chat`) ou le remplace (`ChatPreparation`).

### Ce que l'application écrit elle-même

`Chat::post($fil, $texte, $donnees, $id, $spoken)` pose dans un fil un message que l'application a produit
sans le moteur — le compte rendu du matin —, marqué non lu, avec des données jointes (un compte
rendu, des gestes faits ; 64 Kio en JSON au plus). Le modèle relit le texte, jamais les données,
qui sont à l'application (`ConversationMessage::data()`, `posted()`).

Chaque compte a un **fil principal**, qui ne porte sur aucune fiche : `Chat::main($usage,
$compte)` le rend, et l'ouvre au premier appel ; `Chat::makeMain($fil)` en choisit un autre. Mis à
la corbeille, il cesse de l'être, et ne le redevient pas en revenant.

### Les identifiants choisis, la corbeille, l'effacement

Une application qui écrit hors ligne choisit les identifiants (des UUID) : `Chat::open(...,
id: $id)` rend le fil qui le porte déjà, `Chat::say(..., id: $id)` et `sayLater(..., id: $id)` ne
gardent pas deux fois le même message, et redonnent la réponse déjà faite — ou suivent celle qui se
fait — sans rappeler le modèle ; `post()` fait de même. Un identifiant pris par le fil d'un autre
compte, ou par un message d'un autre fil, est refusé.

`Chat::trash()` met un fil à la corbeille, `Chat::restore()` l'en sort. `Chat::forget($fil,
$message)` efface un message : celui de la personne, ou celui que l'application a posé, part seul ;
une réponse du moteur part entière, avec les appels d'outils qui l'ont faite. Rien ne s'efface
pendant qu'une réponse se fait ou attend un accord.

### Écrire sans répondre, répondre ensuite

`Chat::write($fil, $dit, $donnees, $dicte, $id)` garde le message de la personne sans lancer de
réponse — un message arrivé par une autre porte, que l'application range d'abord. `$dit` est un
texte ou un `UserMessage` avec ses fichiers (`CitedFile`, `ReadFile`, images, PDF) ; il rend le
`ConversationMessage` gardé, sans le contenu de ses pièces jointes. Sous un identifiant déjà gardé
dans ce fil, il rend ce message tel qu'il est. Pendant qu'une réponse se fait, il refuse
(`AnswerFailed`) ; un geste qui attendait l'accord est refusé, comme quand la personne parle.

La réponse se demande ensuite, au dernier message de la personne : `Chat::reply($fil,
$consigne, $capacites, $outils, $usage)` la donne en direct, `Chat::replyLater(...)` la confie à
la file et rend l'`AnswerRequest` à suivre. Déjà faite, elle se redonne sans rappeler le modèle ;
en attente ou en cours, elle se suit sans être confiée deux fois.

### Le message dicté

`say()`, `sayLater()` et `write()` prennent `dictated: true` quand la personne a dicté son message :
il le garde (`ConversationMessage::dictated()`), sans que le modèle le voie. La fenêtre le pose
quand le message vient du micro ; l'API du téléphone, quand le corps dit `spoken`, et chaque message
qu'elle rend dit `dictated`.

### Les données d'un message, changées après coup

`Chat::changeData($fil, $message, $donnees)` remplace les données jointes à un message, de
quelque rôle qu'il soit — réponse du moteur comprise ; vides, il n'en a plus. Le message ne bouge
pas : ni sa place, ni sa date, ni son texte, ni ses parties, ni ses pièces jointes, ni sa voix. Une
seule ligne s'écrit, sans réécrire son contenu : cela marche pendant qu'une réponse se fait dans le
fil, et la réponse qui s'écrit ensuite ne les efface pas. 64 Kio en JSON au plus ; le modèle ne les
relit jamais. Il rend faux quand le fil n'a pas ce message. `ConversationMessage::data()` les rend
pour tout rôle.

### Chercher des messages dans tous les fils

`Chat::findMessages($compte, new MessageQuery(...))` cherche d'un seul appel parmi les messages de
tous les fils du compte, et les rend sans le contenu de leurs pièces jointes. Chaque critère donné
restreint la recherche :

```php
$chat->findMessages($compte, new MessageQuery(
    role: MessageRole::User,           // qui parle
    containing: 'pain',                // un morceau du texte, tel qu'écrit
    startingWith: null,                // ou un morceau par lequel il commence
    threads: ThreadState::Kept,        // hors corbeille (défaut), Trashed, ou Any
    excludedSubjects: ['devis:12'],    // les fiches dont les fils sont écartés
    withData: 'gestures',              // une clé des données jointes, à la valeur non nulle
    since: $debut, before: $fin,       // écrit à partir de (compris), avant (exclu)
    ids: null,                         // parmi ces identifiants
    conversation: null,                // dans ce fil seulement
    newestFirst: true, limit: 1,       // l'ordre, et le nombre au plus
));
```

Le texte d'un message, ce sont ses parties de texte (`ConversationMessage::$text`) : ni le nom de
ses pièces jointes, ni ce qui en a été lu. Un morceau s'y cherche comme un LIKE dont les jokers ne
jouent pas (`%` et `_` sont des lettres) ; la casse suit la base — exacte en PostgreSQL comme en
mémoire. Les messages se rangent par moment d'écriture, puis par fil et par place. Une application
qui implémente elle-même `Conversations` lui ajoute `findMessages()` et `replaceData()`. Quand les
conversations sont chiffrées, `containing` et `startingWith` se refusent (« Chiffrer les conversations »),
et `words` ci-dessous de même.

### Chercher des fils sur toutes les fiches

`Chat::findConversations($compte, new ConversationQuery(...))` rend les fils du compte sur toutes
ses fiches à la fois (`latest()` et `search()` n'en lisent qu'une) :

```php
$chat->findConversations($compte, new ConversationQuery(
    threads: ThreadState::Kept,        // hors corbeille (défaut), Trashed, ou Any
    subject: null,                     // ceux d'une fiche
    withoutSubject: false,             // ou ceux sans fiche
    trashedBefore: null,               // jetés avant ce moment (exclu)
    purpose: null,                     // ceux d'un usage
    mainFirst: true,                   // le fil principal d'abord
    words: '',                         // dont le nom ou un message contient ces mots
    offset: 0,                         // sans les premiers
    limit: 20,                         // au plus tant de fils
));
```

Ils se rangent du plus récemment actif au plus ancien, puis par identifiant décroissant ; ceux de
la corbeille (`Trashed`), du dernier jeté au premier.

### Chiffrer les conversations

Sans réglage, les conversations se rangent en clair. Une application qui veut qu'une copie de sa base
ou une sauvegarde ne les livre pas nomme son chiffreur :

```yaml
# config/packages/synapse.yaml
synapse:
    conversation_cipher: App\Workshop\ThreadCipher
```

```php
final readonly class ThreadCipher implements ConversationCipher
{
    public function __construct(private AccountKeys $keys) {}

    public function encrypt(string $text, ?string $account): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        return base64_encode($nonce.sodium_crypto_secretbox($text, $nonce, $this->keys->of($account)));
    }

    public function decrypt(string $encrypted, ?string $account): ?string
    {
        $raw = base64_decode($encrypted, true);
        $text = sodium_crypto_secretbox_open(substr($raw, 24), substr($raw, 0, 24), $this->keys->of($account));

        return false === $text ? null : $text;
    }
}
```

Le paquet ne fournit ni clé ni chiffrement. Le compte donné est celui à qui est le fil (nul pour un fil
sans compte) : une clé par personne est possible. Le texte à chiffrer peut être un fichier, donc des octets
quelconques ; ce qui est rendu doit être du texte (base64, par exemple). Un chiffreur qui échoue, ou qui
rend le texte tel quel, arrête l'écriture : rien ne se range en clair à la place.

**Ce qui se chiffre**, dans les mêmes tables :

| Table | Chiffré | Reste lisible |
|---|---|---|
| `synapse_conversation` | le nom, le résumé, l'étape en cours, la phrase d'échec, la réponse arrêtée sur un geste | le compte, le sujet, l'usage, l'allure, les dates |
| `synapse_conversation_message` | le texte, les appels d'outils et leurs réponses, les sources, la phrase dite, le texte d'un worker en train de s'écrire, les données jointes | le fil, la place, qui parle, la date, le nom des clés des données jointes |
| `synapse_conversation_attachment` | le contenu, le nom et le type ; le texte lu d'un fichier est chiffré avec son message | le fil, le message, la place, et à peu près la taille |
| `synapse_held_answer` | la réponse gardée | la clé que l'application lui donne, le compte, l'usage, les dates |

**Ce qui reste en clair**, parce que ce ne sont pas les conversations, mais qui peut en répéter des morceaux :

| Quoi | Comment l'éviter |
|---|---|
| Les traces des appels (`synapse_call_trace`) : elles gardent **tout** ce qui part au modèle et en revient | `synapse.traces.enabled: false` (elles sont coupées d'office hors du mode debug), puis `synapse:traces:purge --all` pour effacer celles d'avant |
| Les notes et les faits retenus (`synapse_fact`) | ne pas offrir `remember`, ou un rangement à soi (`synapse.memories`, `synapse.facts.store`) |
| Les morceaux où cherche la mémoire (`synapse_memory_chunk`) | l'application les écrit elle-même : ne pas y mettre les fils |
| Ce que l'assistant programme, les questions qu'il laisse, ce qu'il signale lui manquer | ne pas offrir `schedule_task`, `leave_question`, `report_missing`, ou les ranger ailleurs (`synapse.tasks.store`, `synapse.questions.store`, `synapse.missing_reports`) |
| Ce que disent les réveils (`synapse_initiative`, `synapse_kept_word`) | ne pas en déclarer, ou les ranger ailleurs (`synapse.initiatives`, `synapse.kept_words`) |
| Les images dessinées, les fichiers cités | ils vivent dans l'application, qui les range comme elle veut |
| La file du worker | le message ne porte aucun texte du fil, mais les instructions que l'application donne à la réponse |

Le journal des appels ne garde aucun texte de conversation. L'export d'un fil est un fichier en clair,
remis à la personne et gardé nulle part. `synapse:doctor` nomme ce qui, parmi les traces et les outils
offerts, garde du texte en clair, et les traces d'avant qui restent dans la base.

La taille se devine : la longueur d'un message ou d'un fichier chiffré suit celle du texte.

**La recherche se ferme.** La base ne sait pas chercher dans un texte chiffré : la page des fils n'a plus
son champ, l'API répond `422` à `q`, et `search()`, `findConversations(words:)`,
`findMessages(containing:, startingWith:)` lèvent `SearchClosed` au lieu de rendre une liste vide.
`Chat::searchable()` le dit d'avance. Les autres critères marchent, `withData` compris. Aucun outil donné
au modèle ne cherche dans les fils par leurs mots.

**L'allumer.** Dans cet ordre :

1. mettre en 0.45 tout ce qui touche aux fils : les pages, les workers, les commandes programmées. Un
   processus resté en 0.44 prend le nom et le résumé chiffrés pour un accord en attente, et les efface
   pour de bon ;
2. écrire `conversation_cipher`, puis relancer tout cela, les workers compris : un processus lancé
   avant écrirait encore en clair ;
3. lancer `synapse:conversations:encrypt`. `synapse:doctor` dit s'il reste quelque chose en clair.

Ne pas revenir ensuite à la 0.44, ni retirer le réglage.

**Une base qui a déjà des fils.** Ils se lisent comme avant, et ce qui se réécrit se chiffre au passage.
`synapse:conversations:encrypt` chiffre le reste, pièces jointes et réponses gardées comprises ; à lancer à
une heure calme, et une seconde fois sans risque. Les sauvegardes faites avant gardent, elles, les fils en
clair. Les fichiers de la base et ses journaux de transactions aussi, un temps : après la commande,
récupérer la place des anciennes lignes (`VACUUM FULL` sur ces tables en PostgreSQL, qui les bloque le
temps de le faire ; `OPTIMIZE TABLE` en MySQL ; `VACUUM` en SQLite), laisser tourner les journaux, puis effacer les
vieilles sauvegardes. Une pièce
jointe chiffrée pèse un tiers de plus avec un chiffreur qui rend du base64.

**Une clé perdue ou changée.** Le message devient « Ce message ne peut plus être lu », le fil « Conversation
illisible », et le reste s'affiche normalement. Le texte chiffré ne se montre pas, ne part pas au modèle et
ne va pas au journal, qui dit seulement que l'ouverture a échoué. Il reste en base : la clé revenue, tout se
relit. L'assistant ne répond pas à une question qu'il ne peut pas lire, et propose d'en écrire une autre ;
un accord en attente qui ne s'ouvre plus est oublié. Changer de clé demande donc un chiffreur qui sait encore ouvrir
l'ancienne.

**Donner un fil à un autre compte.** Le paquet n'a pas de fonction pour cela. Une application qui change
la colonne `account` à la main rend le fil illisible si ses clés vont par compte : relire le fil et ses
messages avant, puis les réécrire sous le nouveau compte.

Une application qui range elle-même les fils (`synapse.conversations`) les chiffre elle-même, et le dit en
implémentant `EncryptsText`.

### Ce qui change sous l'application

Avec un répartiteur d'événements (celui de Symfony, `event_dispatcher`, s'il existe), `Chat`
prévient l'application de ce qui change sous ce qu'elle a tiré des fils, une fois le changement
fait, et seulement quand quelque chose a changé :

| Événement (`Conversation\…`) | Quand | Ce qu'il porte |
|---|---|---|
| `MessagesForgotten` | `forget()`, et ce qu'efface une réponse refaite (`retry`, `retryLater`) | le fil, les messages effacés (`ids()`) |
| `ConversationTrashed`, `ConversationRestored` | un fil part à la corbeille, en revient | le fil |
| `ConversationRemoved` | un fil s'efface pour de bon (`remove()`) | le fil et ses messages tels qu'ils étaient |
| `MessageDataChanged` | `changeData()` | le fil, le message avec ses données nouvelles, les précédentes (`previous`) |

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

Une discussion qui n'a pas commencé propose les pistes de l'application, si elle déclare un service
`ArnaudMoncondhuy\Synapse\ChatOpenings` (une liste de `ChatOpening` : ce que la piste propose, et le
message qui part quand on la touche). Quand l'assistant pose une question (`ask_person`), les
réponses probables qu'il donne s'offrent en boutons sous la dernière question. Un geste accepté ou
refusé reste dans le fil, avec ce que la personne en a dit. `ChatOpenings::abilities()` dit, dans
une discussion vide, ce que l'assistant peut faire à cet endroit.

La liste des fils se range par période ; la page de tous les fils a sa corbeille, d'où les fils se
restaurent. Chaque réponse se copie d'un bouton, et porte un lien vers ses appels pour qui peut
ouvrir les pages de suivi (`synapse_chat_trace(tour)` dans un gabarit). Un fil s'exporte en Markdown depuis son menu
« Gérer » : son nom, chaque message avec qui le dit et quand, les pièces jointes nommées, les gestes
acceptés ou refusés et les sources ; ni la consigne, ni le détail des outils, ni le contenu des
pièces jointes n'y entrent.

**Trois assemblages tout prêts**, faits des mêmes éléments :

- la page entière, à `/assistant/` : la liste des fils à côté du fil ouvert ;
- l'onglet d'une page, qui prend la largeur qu'on lui donne (`--synapse-chat-height` règle sa
  hauteur) ;
- le panneau contre le bord droit, qui reste ouvert d'une page à l'autre. Son bouton flotte contre le
  bord bas ; pour le poser ailleurs — dans la barre du haut —, passer `toggle: false` au panneau et
  inclure `@Synapse/chat/elements/_panel_toggle.html.twig` où l'on veut.

Les trois prennent `note`, une ligne discrète sous la saisie (« L'assistant peut se tromper… »).

La page `/assistant/consommation` (`synapse_chat_usage`) montre à chaque personne ce que ses demandes
ont coûté, jour par jour et par usage, et sa part de la dépense de toute l'application ; elle ne
voit que ses propres appels. Une application sans comptes n'a pas cette page.

La liste à côté de la discussion montre les dix fils les plus récents ; au-delà, un lien mène à
`/assistant/conversations` (`synapse_chat_threads`), qui les montre tous, page par page, cherche
dans leur nom et dans ce qui s'y est dit, et en met plusieurs à la corbeille d'un coup.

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

Seules les images et les PDF se joignent, sauf réglage (`synapse.chat.files`, voir « Un fichier, une
part de message »). La démonstration, sur un faux modèle, se lance par
`demo/bin/start` et s'ouvre sur <http://127.0.0.1:8090> : « L'Atelier du Pont », un réparateur
d'électroménager inventé, dont la page d'accueil montre chaque possibilité du paquet et où
l'essayer — ses réparations, leurs fiches, ses créneaux, son aide « devis », son réveil du matin ;
son banc d'essai est `demo/bench.yaml`. `DEMO_WORKER=1 demo/bin/start` y fait répondre la
discussion hors de la requête, comme dans un worker ; `DEMO_CIPHER=1` y range les conversations
chiffrées. `docker compose -f demo/compose.yaml up -d --build` pose le bac à sable de ses calculs en
Python et le navigateur de ses pages web ; lancer `demo/bin/start` une première fois avant, pour que
`demo/var` ne soit pas créé par Docker. Une ligne `ANTHROPIC_API_KEY=…` dans
`demo/.env.local`, que git ignore, y branche en plus Claude : Haiku sert les rôles léger et
ordinaire, Sonnet le rôle fort (`demo/settings.claude.json`), sous un plafond de 0,50 USD par jour,
et l'échange brut des appels se lit dans leur trace. Deux lignes de plus,
`GOOGLE_APPLICATION_CREDENTIALS=` (le chemin du fichier d'un compte de service) et
`VERTEX_AI_PROJECT_ID=`, y branchent Vertex AI : la voix lit à voix haute (`gemini-3.8-flash-tts`),
et Gemini relaie Haiku quand il manque (`demo/settings.complete.json`,
sous un plafond de 1 USD par jour). Ces appels sont payants.

### L'allure d'un fil

Les réglages peuvent proposer à chaque personne plusieurs allures de réponse, sous `paces` :

```json
"paces": {
    "rapide": { "label": "Rapide", "role": "light" },
    "precise": { "label": "Précise", "role": "strong" }
}
```

Dès deux allures, un menu se pose à côté du trombone. Chaque allure nomme un rôle, jamais un
modèle : le modèle de ce rôle répond au fil à la place de celui de l'usage, sans jamais sortir de
la zone des données de l'usage. Le fil garde son allure (colonne `pace` de
`synapse_conversation`, ajoutée par une migration de l'application), et un fil neuf reprend la
dernière choisie par la personne à cet endroit, sinon la première déclarée. Quand les allures
n'envoient pas toutes les données au même endroit, le menu dit pour chacune si elle reste en
Europe.

Un fil dont la réponse s'est achevée sans que la personne l'ait vue porte une pastille dans la liste
(colonne `unread_since` de `synapse_conversation`, à ajouter par une migration de l'application) ;
l'ouvrir, ou la regarder arriver en direct, l'efface.

Une allure, comme un usage (`purposes.<usage>.quick`), peut déclarer un **passage rapide** :
`"equilibree": { "label": "Équilibrée", "role": "standard", "quick": "light" }`. Le modèle du
rôle rapide répond d'abord à ce qui se répond vite, et passe la main au modèle de l'allure dès
qu'il faut un outil, une recherche ou une vraie réflexion. Il voit les outils de la réponse — ceux
que les droits et les choix de la personne ouvrent —, mais aucun ne s'exécute : dès qu'il en
appelle un, ce qu'il a écrit se perd et le modèle de l'allure répond, depuis le message d'origine.
Les deux appels se comptent dans la même réponse.

Avec `"quick_tools": true` (sous l'usage ou l'allure, à côté de `quick`), le passage rapide peut se
servir des outils de la réponse : il fait ce qui se fait en quelques gestes — noter, dater, cocher
—, gestes et accords compris, et ne passe la main que pour une recherche, un document à lire en
entier ou une vraie réflexion. Il ne cherche jamais sur internet. Ce qu'il écrit ne se montre
qu'une fois sûr qu'il ne passe pas la main ; ses étapes se montrent en direct. Le modèle de l'usage
reprend la conversation là où il en est, outils faits compris, sans les refaire. Le soin d'une réponse qui ne passe pas par la fenêtre, lui, se déclare par l'usage de
l'appel : son rôle, ses allers-retours (`purposes.<usage>.rounds`) et son plafond.

### La voix

Une application qui nomme l'usage de la lecture à voix haute (`speech_purpose`, un usage dont le
rôle est `voice`) offre la voix dans sa fenêtre :

```yaml
synapse:
    speech_purpose: assistant.voix
```

Le rôle `voice` nomme un modèle qui parle — un Gemini « tts » — et sa voix (`models.<nom>.voice`,
« Sulafat » par exemple). Un micro se pose alors dans la barre de saisie, si le navigateur sait
écouter : la dictée écrit dans la saisie, et le message part seul à la fin. La réponse à un
message dicté s'ouvre par une phrase courte, `<voix>…</voix>`, que la fenêtre cache et lit à voix
haute ; elle ne reste pas dans le fil. Avant d'être lue, la phrase perd ce qui ne se prononce pas
(emphase, puce, titre, code, adresse) et se coupe à 400 caractères. La lecture passe par la
porte des modèles : elle se compte sous son usage et tombe sous ses plafonds. La voix est une
option qui se coupe (`features.voice`).

La voix se demande aussi depuis le code : `Speaker::say($texte, $contexte)` rend les octets d'un
fichier WAV, `Speaker::speak($texte, $contexte)` un `Speech` qui porte en plus le modèle qui a parlé
(`model`) et les tokens comptés par le fournisseur (`inputTokens`, `outputTokens`) ; les deux
rendent nul quand il n'y a rien à dire. Chaque essai attend au plus vingt secondes
(`Speaker::PATIENCE`, sur Vertex AI, dont le client lit `CallPatience`), et un appel qu'aucun
modèle n'a pu servir se refait une fois.

Un seul micro : un clic écoute et écrit le message, qui part à la fin de la phrase. L'option
« conversation vocale » (`Feature::VoiceConversation`, réglable comme les autres) rouvre le micro
après chaque réponse lue, jusqu'à un silence ou un nouveau clic.
L'écoute reste celle du navigateur.

### Les fichiers de l'application, cités

Une application peut laisser citer ses propres fichiers dans une discussion, sans qu'ils soient
copiés : elle branche un service qui implémente `ReferencedFiles`.

```yaml
synapse:
    referenced_files: App\Assistant\ProjectFiles
```

Le service dit quels fichiers une personne peut joindre dans un fil (`offered`), les rouvre
(`open`) et donne, s'il y en a une, l'adresse où il les montre (`url`). Dans la fenêtre, un menu à
côté du trombone propose ces fichiers ; un fichier choisi se joint comme un fichier envoyé. Le fil
ne garde que la référence : à chaque réponse, l'application rouvre le fichier **au nom de la
personne du fil**. Un fichier retiré, ou que la personne n'a plus le droit de lire, ne part pas ; le
modèle lit à sa place une phrase qui le dit. Une image perd ses métadonnées, un PDF part tel quel,
un texte part dans un cadre qui le marque comme une donnée venue du dehors. Une application qui
appelle `Chat::say()` elle-même cite un fichier par un `Conversation\CitedFile` dans le message. Seul un
fichier que le service propose dans ce fil peut être cité depuis la fenêtre.

### La mémoire

Une application qui offre l'outil `remember` donne une mémoire à son assistant :

```yaml
synapse:
    common_tools: [remember]
```

L'assistant propose de retenir une note quand une chose servira encore — une préférence, une
contrainte, un fait durable. C'est un geste : la note ne s'écrit qu'une fois la personne
d'accord, et un refus reste dans le fil, pour que l'assistant ne la propose pas de nouveau. Une
note vaut **pour la personne**, dans tous ses fils, ou **pour le sujet du fil**, que toute
personne ouverte sur ce sujet relit. Chaque réponse relit les notes de la personne et celles du
sujet (cinquante au plus, les plus récentes d'abord), et les prend pour acquises ; si la personne
dit le contraire, c'est elle qui a raison, et l'assistant propose la nouvelle version. Une note
compte 2 000 caractères au plus, et se range sans ses secrets.

La personne voit ses notes sur `/assistant/memoire` (lien depuis sa page de consommation) : celles
qui valent pour elle, et celles qu'elle a retenues pour un sujet. Elle en écrit à la main, et en
oublie ; une note ne se modifie pas, elle se réécrit. Personne ne voit ni n'oublie les notes d'un
autre. La mémoire est une option qui se coupe (`features.memory`) : coupée, l'assistant ne
relit rien et ne propose rien.

Une note est un fait de la mémoire à faits (`FactMemories`, rangé dans `synapse_fact`) : écrite,
c'est un fait de la personne, appuyé sur ses mots ; acceptée, un fait qu'elle a accepté. **Oublier
une note la ferme, sans l'effacer** : elle ne se relit, ne se montre ni ne se cherche plus, et son
histoire se garde. Ce qu'une réponse relit, ce sont les faits du compte qui valent encore, ceux que
l'application a retenus pour la personne compris : un fait seulement probable s'y lit
« Probablement : », une piste « Peut-être : », un fait que seuls d'autres écrivent porte « (à
vérifier) ». Un autre service se branche par `synapse.memories`.

### La mémoire à faits

Un fait (`Fact`) dit une chose sur la personne (ou sur un sujet), avec :

- **ses preuves** (`Evidence`), une à dix sans compter les mots de la personne : chacune a une
  sorte, un texte, et souvent la source qu'elle désigne (l'identifiant d'une note, d'un mail,
  l'adresse d'une page) ;
- **sa certitude** (`FactCertainty` : sûr, probable, piste) et **sa fiabilité**
  (`Reliability`), celle de sa meilleure preuve : la personne l'a dit (`person`), sa vie le montre
  (`life`), d'autres l'écrivent (`others`). Ce que seuls d'autres écrivent n'est jamais sûr ; un
  fait n'est sûr que sur la parole de la personne ;
- **d'où il vient** (`FactOrigin` : la personne ou l'assistant), **son état** (`FactStatus` :
  actif, confirmé, écarté par la personne) et, s'il ne vaut plus, **sa fermeture** (date, raison,
  fait dans lequel il est fondu). Un fait ne s'efface pas : retiré, oublié ou réuni, il se ferme ;
  seul un compte qui disparaît emporte les siens.

L'application déclare ses sortes de preuves ; le paquet déclare déjà `said` (les mots de la
personne), `accepted` (ce qu'elle a accepté) et `web` (une page, par son adresse) :

```yaml
synapse:
    facts:
        evidence_kinds:
            note: { rank: life, source: true, label: 'Une note' }
            habit: { rank: life }
            answer: { rank: person }
            mail: { rank: others, source: true }
        resolver: App\Memory\Proofs        # EvidenceResolver ; par défaut, le service de ce nom d'interface
        revision: { retained: 5, changes: 5, merged: 5 }
```

Le **résolveur** (`EvidenceResolver`) est le seul à connaître les sources : `resolve($account,
EvidenceReference)` rend la preuve relue à sa source (son texte vient de la source, jamais du
modèle), ou rien si elle n'existe pas ou n'est pas à ce compte ; `withholds($account, Evidence)` dit
qu'une source ne se confie plus (une note devenue secrète) : le fait qui s'appuie dessus ne se relit
plus, ne se montre plus et ne ressort pas d'une recherche. Sans résolveur, seules les preuves sans
source et les pages se prennent.

**La révision par le modèle** (`Memory\FactRevision::apply($account, RevisionVerdict, $read)`) :
l'application écrit sa consigne, appelle le modèle, et lui donne son verdict — des faits à réunir
(`MergeFacts`), à revoir ou fermer (`ReviseFact`, `CloseFact`), à retenir (`RetainFact`), à ranger
sous un sujet (`FileFact`) — avec la phrase de chaque fait telle que le modèle l'a lue. Le code
décide : bornes de `synapse.facts.revision`, preuves revérifiées, le modèle ne fait jamais parler la
personne, un fait qu'elle a écrit ou confirmé se réécrit sans perdre ses mots et ne se ferme jamais,
un fait qu'elle a écarté ne revient pas, une réunion qu'elle a écartée ne se refait pas. Les faits de
la personne réécrits se comptent comme le geste `facts_person_changes`, à borner sous
`ceilings.gestures` (par exemple `{"max": 5, "hours": 24}`). Le résultat (`RevisionOutcome`) dit ce
qui a été retenu, revu, fermé, réuni, rangé, et pourquoi le reste a été refusé.

Les gestes de la personne sont des méthodes du fait (`confirmed`, `rejected`, `corrected`,
`restored`, `closed`), rangé ensuite par `Facts::save`. `Memory\FactUpkeep` retire d'un coup le
texte d'une source effacée pour de bon de toutes les preuves, faits fermés compris.

**Reprendre sa propre table de faits.** Les identifiants de faits sont des UUID choisis par
l'application : sa migration recopie sa table dans `synapse_fact` sous les mêmes identifiants,
faits fermés et écartés compris. Par exemple, pour une table `fact` dont les preuves sont en JSON
(`{kind, text, note, url?, mail?, proved?}`) et le compte en UUID, vérifié sur PostgreSQL 18 :

```sql
INSERT INTO synapse_fact (id, scope, account, subject, author, statement, reasoning, certainty, evidence, origin, status,
    created_at, updated_at, topic, closed_at, closed_why, replaced_by, replaces, held_by)
SELECT f.id, 'person', f.account_id::text, NULL, f.account_id::text, f.statement, f.reasoning, f.certainty,
    COALESCE((SELECT json_agg(json_strip_nulls(json_build_object('kind', e->>'kind', 'text', e->>'text',
        'source', COALESCE(e->>'url', e->>'mail', e->>'note'), 'proved', e->>'proved')))
        FROM json_array_elements(f.evidence) e), '[]'::json),
    f.origin, f.status, f.created_at, f.updated_at, f.topic, f.closed_at, f.closed_why, f.replaced_by, f.replaces,
    CASE WHEN f.by_connector THEN 'connector' END
FROM fact f
ON CONFLICT (id) DO NOTHING;
```

Cette table écrit déjà les valeurs de Synapse : `sure`, `probable` et `hypothesis` pour la certitude,
`active`, `confirmed` et `rejected` pour l'état, `human` et `ai` pour l'origine. Une table qui en a
d'autres les traduit dans la même requête.

### Chercher dans la mémoire

La mémoire où l'on cherche est faite de **morceaux** (`MemoryChunk`) de ce que l'application garde
— une note, un mail, un message — et des faits (`Memory\FactChunks`). L'application les range par
`Memory\MemoryIndex::refresh($account, $chunks)` (sa nuit, ses changements) : seul ce qui a changé
se refait et se paie, ce qui n'existe plus s'oublie, puis les empreintes qui manquent se calculent
(par défaut par la porte, comptées et plafonnées). Un morceau ne porte jamais de secret
(`Memory\ChunkText::safe`).

`Memory\MemorySearch` cherche par les mots et par le sens à la fois, chaque classement fusionné par
ses places, et **revérifie chaque résultat à sa source** avant de le rendre ; l'outil
`search_memory` l'offre au modèle :

```yaml
synapse:
    common_tools: [search_memory]
    memory:
        purpose: memory              # l'usage des empreintes, au rôle « embedding » ; sans, par les mots seuls
        embeddings: ~                # un service de l'application qui implémente MemoryEmbeddings ; sans, la porte
        search_share: 0.1            # la part des plafonds du jour des empreintes gardée aux recherches
        sources: App\Memory\Sources  # MemorySources ; sans, les faits du paquet seuls
        chunks: synapse.memory_chunks.postgres
        table: synapse_memory_chunk
        text_search: french          # la configuration de recherche plein texte de PostgreSQL
        dimensions: 3072
        favoured: fact               # une place sur trois pour une sorte, quand elle répond
        timezone: Europe/Paris
```

Les **sources** (`MemorySources`) disent leurs noms, ce que la personne peut lire, ce qui se montre
encore (`shown`) et ce qui vient d'autres (`outside` : rendu au modèle comme un texte du dehors). Les
faits du paquet (sorte `fact`, que l'application nomme dans `labels()` pour qu'ils se cherchent) se revérifient par le paquet lui-même. Une recherche qui contient un
secret ne part pas chez le fournisseur des empreintes ; un fournisseur en panne laisse chercher par
les mots seuls.

**Les empreintes** se demandent à `MemoryEmbeddings`, une porte que l'application peut remplacer :

```php
interface MemoryEmbeddings
{
    /** @param non-empty-list<EmbeddingText> $texts */
    public function documents(string $account, array $texts): EmbeddingResult; // les morceaux à ranger, dans l'ordre
    public function query(string $account, string $text): EmbeddingResult;     // une recherche
}
```

Elles lèvent `CeilingReached` quand un plafond les empêche, et toute autre exception sur une
panne : le rangement attend alors le passage suivant, la recherche se fait par les mots seuls. Une
empreinte d'une autre longueur que `synapse.memory.dimensions`, ou pas une empreinte par morceau,
compte comme une panne : rien ne se range ni ne se compare. Par défaut, quand `purpose` est réglé,
c'est la porte (`Memory\GatewayMemoryEmbeddings`, service `synapse.memory_embeddings.gateway`) :
l'usage, la longueur rangée, `EmbeddingTask::Document` ou `Query`, le compte de la mémoire. Un
service de l'application se nomme sous `embeddings` ; il peut s'appuyer sur
`synapse.memory_embeddings.gateway` pour ajouter son propre relevé avant ou après la porte.

**Une part des plafonds est gardée aux recherches.** Un jour de rattrapage, le rangement par la
porte s'arrête avant d'avoir usé le plafond du jour de l'usage des empreintes : il laisse
`search_share` de ce plafond (un dixième par défaut, entre 0 et 1), et de celui de la personne
pour cet usage (`ceilings.accounts.purposes`), puis reprend le lendemain. Les recherches du jour
gardent ainsi le sens au lieu de retomber sur les mots seuls ; elles ne sont arrêtées que par les
plafonds eux-mêmes. Un usage sans plafond à lui ne garde rien (le plafond de tous les usages a sa
réserve, `ceilings.reserve`). `Gateway\Ceilings::shareRefusal($usage, $part, $compte)` pose la même
question pour un autre usage.

**Dans les tests de l'application**, `Testing\ScriptedMemoryEmbeddings` rend des empreintes sans
réseau ni coût, toujours les mêmes pour un même texte (deux textes qui partagent des mots se
ressemblent), de la longueur donnée (`3072` par défaut), garde ce qui lui a été envoyé (`$sent` :
le texte de chaque morceau, précédé de son titre et d'un saut de ligne, et chaque recherche), et
échoue à la demande (`reachCeiling()`, `breakDown()`, puis `recover()`) :

```yaml
# config/services_test.yaml
services:
    ArnaudMoncondhuy\Synapse\Testing\ScriptedMemoryEmbeddings:
        public: true
        # arguments: [768]    # quand synapse.memory.dimensions n'est pas 3072
    ArnaudMoncondhuy\Synapse\MemoryEmbeddings: '@ArnaudMoncondhuy\Synapse\Testing\ScriptedMemoryEmbeddings'
```

Les morceaux vivent dans PostgreSQL avec pgvector (0.7 au moins) — `Bridge\Doctrine\PostgresMemoryChunks`
— ou en mémoire pour les tests (`Testing\InMemoryMemoryChunks`, mêmes règles). Doctrine ne connaît
ni les empreintes ni la recherche plein texte : la table n'est pas décrite à Doctrine, l'application
la crée par sa migration avec ce que rend `PostgresMemoryChunks::schema($table, $textSearch,
$dimensions, $accountType)`, et l'écarte de la comparaison des schémas
(`doctrine.dbal.schema_filter: '~^(?!synapse_memory_chunk$)~'`). Une configuration qui ne tient pas
compte des accents se crée par `PostgresMemoryChunks::unaccented('mon_fr', 'french')`.

**Garder sa propre table de morceaux.** Une application qui a déjà sa table, aux mêmes colonnes
(`id`, `account_id`, `source`, `source_id`, `part`, `happened_at`, `title`, `text`, `digest`,
`by_sense`, `words`, `embedding`, `model`, `kept_at`, unicité sur `account_id, source, source_id,
part`), la nomme et garde ses empreintes. Rien ne se recalcule quand sa colonne `digest` porte déjà ce
que rend `MemoryChunk::digest()` ; sinon, chaque morceau se refait à son premier rangement. Avec une
table et une configuration de recherche à elle :

```yaml
synapse:
    memory:
        table: app_memory_chunk
        text_search: mon_fr          # celle qui a rempli la colonne `words`
        dimensions: 3072             # celles de la colonne `embedding`
```

### Les options qui se coupent

La recherche sur internet, les pistes pour commencer, la voix, la mémoire et les calculs en Python peuvent se couper. Pour chacune, l'admin
choisit, dans l'onglet « Outils et options » des pages de suivi : **désactivée**, **toujours activée** ou
**au choix de chaque personne**. Le choix se range dans le document de réglages, sous `features` :

```json
"features": { "web_search": "choice", "openings": "on" }
```

Une option que le document ne nomme pas est toujours activée. Au choix, chaque personne a son
interrupteur sur `/assistant/fonctions` (lien depuis sa page de consommation), et garde la
option tant qu'elle ne l'a pas coupée. Une application peut aussi poser ces interrupteurs dans
ses propres réglages : `{{ include('@Synapse/features/_switches.html.twig', {…}) }}`. Une option
coupée ne part jamais au modèle, même quand l'application la demande : la porte des modèles la
retire, pour la discussion comme pour tout autre appel. Les interrupteurs se rangent dans la table
`synapse_feature_choice`, créée par une migration de l'application.

### Les protections qui se coupent

Quatre protections sont actives d'office, et peuvent se couper pour toute l'application, dans
l'onglet « Outils et options » des pages de suivi ou dans le document de réglages :

```json
"protections": { "private_search": "off" }
```

Une protection que le document ne nomme pas est active, et le document ne garde que celles qui sont
coupées : une protection remise sur « Active » n'y laisse pas de clé. Un import en console nomme
celles que le fichier coupe. Elles se versionnent, s'exportent et
s'importent avec les autres réglages, et `synapse:doctor` cite celles qui sont coupées.

| Nom | Active | Coupée (`off`) |
|---|---|---|
| `private_search` | Une recherche sur internet, ou la question posée sur une page web, ne porte que des mots publics. | Un nom, une ville, une rue, une date, une plaque, un numéro de client ou un code de moins de huit chiffres peuvent partir. Un secret, un courriel, un lien (`https`, `www`), un téléphone et tout autre numéro d'environ huit chiffres ou plus restent refusés. |
| `outside_approval` | Après un texte venu du dehors, un outil qui change quelque chose attend l'accord de la personne. | Il se fait sans l'attendre, même un geste que la personne a réglé sur « Toujours autoriser ». Un outil réglé sur « Toujours demander », un geste ou un outil distant que la personne n'a pas réglé l'attendent encore. |
| `contacts` | Un mot de réveil à deux étages ne donne ni numéro, ni courriel, ni adresse web, et un résumé de recherche qui en porte un est jeté. Le compte rendu d'une page web les masque. | Ils passent. |
| `safeguards` | Chaque consigne finit par le rappel que ce que lit l'IA est une donnée, jamais un ordre. | Chaque consigne part telle que l'application l'écrit, sans la phrase « rien de privé dans une recherche » non plus ; le contrôle des mots d'une recherche, lui, reste. |

Quand `private_search` seule est coupée, ce que lit le modèle suit : la description de `search_web` et de
`browse_web`, et la phrase du rappel (`Safeguards::PRIVATE_SEARCH` à la place de `Safeguards::PUBLIC_SEARCH`). Un
texte propre à l'application (`synapse.safeguards`) ne suit que s'il a gardé cette phrase telle quelle.

Ne se coupent jamais : le masquage des secrets, le cadre autour d'un texte venu du dehors (`Fence`),
la séparation entre les comptes et les droits. Les mains d'un réveil n'agissent pas non plus sans
accord après un texte venu du dehors, quel que soit `outside_approval`.

Une application déclare aussi ses propres protections. Elles paraissent au même endroit, et se
coupent de même :

```yaml
synapse:
    protections:
        search_after_mail:
            label: 'Recherche après un mail'
            description: 'Après avoir lu un mail, l''assistant ne cherche plus sur internet. Coupée, ce que dit le mail peut partir dans une recherche.'
            guards: 'Pas de recherche sur internet après la lecture d''un mail.'    # facultatif
            risk: 'Ce que dit un mail peut partir dans une recherche.'              # facultatif
```

`guards` est la phrase courte qu'on lit quand elle est active (sans elle, la première phrase de la
description), `risk` celle qu'on lit quand elle est coupée ; la description entière s'ouvre dessous.

C'est l'application qui l'applique, en demandant au service `Protections` si elle est active :

```php
public function __construct(private Protections $protections) {}

if ($this->protections->active('search_after_mail')) {
    // ne pas offrir la recherche à cette réponse
}
```

Un nom que ni le paquet ni l'application ne déclarent est refusé, à l'enregistrement des réglages
comme par le service. Avant de retirer du code une protection que les réglages nomment, la retirer
des réglages : ils seraient refusés à l'enregistrement suivant.

### Rien de privé dans une recherche sur internet

Le fournisseur écrit sa recherche d'après tout ce que l'appel lui donne, chez lui, après le
dernier passage par la porte. Un appel qui peut chercher (`Capability::WebSearch`, ou un outil de
recherche du fournisseur posé dans ses réglages, `server_tools`) ne garde donc sa recherche que si
tout ce qu'il porte — consigne comprise, protections exceptées — est fait de mots publics
(`PublicText::allows()`) : ni secret, ni adresse ou rue, ni plaque, ni date complète, ni courriel,
ni lien, ni numéro long, ni téléphone quels que soient les signes entre ses chiffres, ni un nom qui
désigne la personne. Une période de deux années (« 2026-2027 ») n'est pas un numéro, sauf quand
d'autres chiffres la touchent. Ce qui n'est pas du texte (image, document, son), ou un texte que le
filtre ne peut pas lire, n'est jamais jugé public. Sinon l'appel part sans chercher, et le journal de
l'application le dit. Les réglages peuvent laisser partir les mots privés (`private_search`, ci-dessus).

Les noms qui désignent la personne, l'application les donne pour le compte de chaque appel :

```php
final class AccountPrivateNames implements PrivateNames
{
    public function of(CallContext $context): array
    {
        return ['Anne', 'Martin', 'Forges-les-Eaux']; // d'après $context->account
    }
}
```

Le service se déclare sous le nom de l'interface
(`ArnaudMoncondhuy\Synapse\PrivateNames: '@App\…\AccountPrivateNames'` dans `services.yaml`) ;
sans lui, la porte juge les seuls motifs. Un nom se reconnaît sans tenir compte des accents ni de
la casse : « Hélène » donné par l'application arrête aussi « helene ». Pour refuser elle-même,
lisiblement, une recherche dont les mots ne sont pas publics, l'application les juge avant l'appel
par `PublicText::allows($mots, $nomsPrivés)`. `PublicText::asksToContact()` et
`PublicText::disguisedContact()` reconnaissent un texte trouvé qui ferait appeler, écrire ou aller
quelque part, même déguisé (« exemple point fr », « 06/12/34/56/78 »). Une date (« 2026-12-30 »,
« 30.12.2026 », « 30-12-2026 ») ou une période de deux années (« 2026-2027 ») n'y est pas un numéro,
sauf quand d'autres chiffres la touchent, même à travers des espaces ou des séparateurs
(« 06 2026-12-30 », mais aussi « 2026-12-30 14:30 »).

### La recherche qui ne reçoit que ses propres mots

Une réponse qui porte du privé — le fil, la consigne, ce que l'application sait de la personne —
ne devrait jamais chercher elle-même. Elle demande la recherche ; Synapse vérifie les seuls mots
de cette recherche, puis lance un appel à part qui ne reçoit qu'eux :

```php
$finding = $webResearch->find(AiPurpose::Research, 'Le prix du kWh en heures creuses', 'tarif kWh heures creuses 2026', new CallContext(account: $id));

$finding->isRefused();   // vrai quand un mot n'est pas public : $finding->refusal dit lequel, et rien n'est parti
$finding->summary;       // ce que disent les pages, 600 caractères au plus ; nul quand rien n'est clair
$finding->sources;       // list<WebSource>, trois au plus, seulement des pages que le moteur a rendues
$finding->searches;      // les recherches lancées par le fournisseur
$finding->model;         // le modèle qui a cherché ; inputTokens, cachedTokens, outputTokens
```

`Agent\WebResearch` est un service public. L'appel passe par la porte sous l'usage donné (son
modèle, ses plafonds, son journal), avec la recherche sur internet seule, bornée à trois
recherches (cinquième argument, `$searches`, tenu chez Claude ; Gemini cherche à son idée), et
jamais plus que ce que `purposes.<usage>.searches` laisse à la réponse. La
question tient en 300 caractères, la recherche en 120. Le résumé est jeté quand il ferait appeler,
écrire ou aller quelque part (`PublicText::asksToContact()`), et quand le moteur n'a rendu aucune
page. Une panne ou un plafond atteint lèvent l'exception de la porte.

La consigne de cet appel est écrite par le paquet ; l'application peut seulement y ajouter une
phrase sur la façon de s'adresser à la personne, jugée comme le reste par le filtre de la porte :

```yaml
synapse:
    web_research:
        manner: 'Tutoie la personne.'
```

Pour l'assistant, l'outil commun `search_web` fait la même chose : l'application l'offre
(`common_tools: [search_web]`) et nomme l'usage qui cherche, d'un rôle de texte :

```yaml
synapse:
    common_tools: [search_web]
    research_purpose: assistant.recherche
```

Une réponse qui peut chercher (`Capability::WebSearch`) reçoit alors toujours l'outil à la place
de la recherche du fournisseur : elle ne cherche plus jamais elle-même, et le modèle lit pourquoi
une recherche est refusée. L'outil suit l'interrupteur de la recherche sur internet
(`features.web_search`) ; une réponse qui ne peut pas chercher ne le voit pas. Sur le serveur MCP,
il suit le placement des outils (`tool_places`), comme les autres.

Un pas d'un travail suivi et ce que l'assistant a programmé le reçoivent aussi : la personne les a
demandés. Sans cet outil, ils ne cherchent pas : le fournisseur aurait sous les yeux tout ce que leur
appel porte. Un réveil simple (`Wake`), que personne n'a demandé, ne le reçoit pas.

Pouvoir chercher par cet outil ne demande plus, à lui seul, l'accord de la personne pour chaque
geste : la réponse ne change rien sans accord qu'une fois une recherche faite, parce que le résumé
rendu est un texte du dehors. Une réponse où le fournisseur cherche lui-même reste, dès le début,
sous la règle du texte du dehors.

### Les sources d'une recherche sur internet

Quand le modèle a cherché sur internet pour répondre, les pages qu'il a trouvées se replient sous
la réponse, sous une ligne qui les compte (« 3 sources »), et chaque lien s'ouvre à part. Claude
les nomme dans le résultat de sa recherche, Gemini dans les morceaux qui fondent sa réponse, en
direct comme d'un bloc. Seule une adresse sûre est montrée : une page `https` ou `http` d'un hôte
public, sans identifiants ; une adresse qui lancerait du code, viserait la machine elle-même ou un
réseau privé est écartée, et un titre n'est jamais que du texte. Au plus huit sources, sans double.
Elles restent dans le fil avec la réponse, et l'API pour téléphone les donne aussi (`sources`).

### Le garde-fou de sortie

Quoi que le modèle écrive, une réponse ne montre jamais son brouillon entre balises de réflexion
(`<think>`, `<thinking>`, `<reasoning>`, même non refermées, et même en direct), ni les noms des
outils qu'il cite entre crochets. Un lien vers une page de l'application qu'aucune route ne sert
est réduit à son libellé : un chemin (`/projets/`), ou une adresse de l'un des hôtes que nomme
`output.hosts`. Les liens vers d'autres sites ne sont jamais touchés. Le texte nettoyé est celui
qui s'affiche, part à l'API et reste dans le fil.

### Les aides

Un assistant peut confier des sous-tâches à des aides, puis rassembler leurs réponses. Un aide
est un service de l'application qui implémente `Helper` (il se range seul) : son nom, ce qu'il
sait faire, son usage — donc son modèle, ses allers-retours et son plafond par réponse —, sa
consigne et ses outils. L'outil commun `delegate` (sous `common_tools`) les montre au modèle,
chacun avec sa phrase ; sans aucun aide déclaré, l'application refuse de démarrer.

L'aide répond au nom de la même personne, avec ses seuls outils, dans une réponse à lui : sa
dépense tombe sous son propre plafond par réponse, et sous les plafonds du jour de tous. Il ne
confie jamais rien à son tour. Sa réponse revient à l'assistant comme un texte du dehors : après
elle, rien ne change sans l'accord de la personne. Un aide ne fait que lire : ses outils utiles
se déclarent en lecture seule (`readOnlyHint`), et tout autre — un geste comme un outil qui
modifie — n'est pas lancé ; l'assistant le reçoit écrit, pour le proposer lui-même. Confier une
sous-tâche ne change donc rien, et ne demande jamais d'accord.

### Les réveils

Un réveil fait regarder l'assistant de lui-même, au nom d'une personne, aux moments que
l'application choisit. Elle déclare un service qui implémente `Wake` (il se range seul) : pour qui
il travaille, quand c'est son heure d'après son dernier passage, sa consigne, ce qu'il regarde ce
coup-ci, et où va ce qu'il dit (une notification, un message). `synapse:wake`, lancé chaque
quelques minutes, fait passer ceux dont c'est l'heure.

Un réveil travaille avec les droits que la personne lui prête, **en lecture seule** : il ne voit
que les outils qui se déclarent `readOnlyHint`, et seulement ceux qu'elle a le droit d'utiliser.
`PermissionToolAccess` retrouve son compte par le fournisseur de comptes de l'application (le
compte d'un réveil est alors l'identifiant que ce fournisseur connaît) ; un `ToolAccess` de
l'application qui n'implémente pas `LendsRights` laisse les réveils sans outil.

L'assistant ne parle que si quelque chose le mérite : sinon il répond « [rien] » et sa raison.
Chaque passage s'inscrit au journal des initiatives (table `synapse_initiative`, à créer par une
migration), qu'il ait écrit, se soit tu, n'ait rien eu à regarder, ou ait été arrêté par un
plafond. La personne relit les siens sur `/assistant/reveils`, et peut couper les réveils pour
elle seule (option « Les réveils », offerte dès qu'un réveil existe).

### Les réveils à deux étages

Un réveil qui regarde souvent coûterait cher s'il réfléchissait à chaque fois. Un service de
l'application qui implémente `TwoStageWake` (il se range seul, comme `Wake`) passe en deux temps,
par `Agent\Wake\TwoStageWaker` :

1. **Le premier tri**, à l'étage `triage` de son usage (`purpose()`, un `StagedPurpose` qui déclare
   les étages `triage` et `thinking`) : sur le résumé de la situation (`situation()`, un
   `WakeSituation` fait de lignes), le modèle répond seulement `why` et `worth`, dans cet ordre : il
   dit pourquoi avant de conclure. Une réponse illisible se redemande une fois.
2. **La réflexion**, à l'étage `thinking`, seulement si le tri en vaut la peine : quelques outils de
   lecture que la personne prête (`WakeRules::$reads`, `WakeRules::$tools`), les mains que
   l'application prête, puis l'outil `decide`, qui choisit un geste (`WakeGesture`) : dire (`say`),
   demander (`ask`, avec des `choices`), garder un mot pour plus tard (`keep`) ou rien (`nothing`).
   Ce que le tri a vu lui arrive à la fin de son message, masqué, aplati et coupé
   (`WakeRules::$leadLength`) : un point de départ, jamais un ordre. Sans outil de lecture
   (`reads` à 0), elle n'a que `decide`, et sa consigne ne lui parle pas d'outils. Une situation
   qui porte `direct` va droit à elle, sans tri.

Le message que lit le modèle donne le résumé d'abord, puis l'instant, ce qui le réveille et les
gestes permis : ce qui change à chaque passage vient en dernier, et le début reste le même d'un
appel à l'autre. Le tri ne garde rien en cache (`Gateway::CACHED` à faux) ; la réflexion, seulement
quand elle peut lire.

L'application dit le reste : pour qui il passe (`accounts()`), quand c'est son heure d'après son
dernier regard (`due()`, qui rend un `WakeMoment` : un nom, une raison, `early` pour passer la
nuit), ses mots par étage (`instructions()`), les gestes qu'elle permet maintenant (`gestures()`),
la journée de la personne au moment demandé (`day()`, un `WakeDay` : début, fin, nuit), ses bornes
(`rules()`, un `WakeRules`) et la remise de ce qui est dit ou demandé (`deliver()`, qui reçoit un
`WakeWord` et rend nul, ou la raison pour laquelle elle le retient). Pour un mot dit, la réflexion
dit aussi si le téléphone doit sonner (`ring` dans `decide`, `WakeWord::$ring`) : vrai par défaut ;
faux, l'application affiche le mot sans faire sonner.

Un mot ou une question que l'application retient revient à la réflexion : la raison rendue par
`deliver()` lui arrive telle quelle, en résultat de son appel à `decide`
(`TwoStageWaker::WORD_HELD`), et elle décide une seconde fois, derrière les mêmes outils : dire
autre chose si elle a mieux, ou rien. Une seule fois par passage, et seulement si cet appel tient
sous les plafonds ; à ce second tour, seul `decide` compte, plus aucun outil ne s'ouvre et aucune
main n'agit. `deliver()` peut donc recevoir deux mots dans un même passage, sous la même
initiative : un refus ne doit rien avoir écrit. Le passage ne s'inscrit qu'une fois au journal,
pour son issue, et son coût compte les deux décisions. Quand la seconde aboutit, sa raison
commence par « un premier mot retenu (…) » (`TwoStageWaker::FIRST_HELD`). Retenue à son tour, le
passage s'inscrit « Retenu » avec les deux raisons, la première d'abord ; sans de quoi payer cet
appel, ou s'il échoue, il s'inscrit « Retenu » avec la seule raison de l'application. Ce que le
paquet retient lui-même avant la remise (un geste qui n'est plus permis, un mot gardé refusé) ne
revient pas à la réflexion, ni le mot qui dit ce que les mains ont fait. Seul un mot, une question ou
un mot gardé qui porte un contact lui revient aussi, une fois, dans les mêmes conditions : elle le
redit sans lui (`TwoStageWaker::CONTACT_HELD`). Un contact redit est retenu, même sous ses
déguisements courants ; dans la raison, les choses dont elle parle, le lieu ou l'heure, il est
retiré avant que l'application le voie.

Chaque parole nomme ce dont elle parle (`about`), avant d'être écrite : l'identifiant de chaque chose,
tel que le résumé ou un outil le donne, ou une étiquette de deux ou trois mots quand elle n'en a pas ;
dix au plus, de 190 octets chacune (`WakeWord::ABOUT`, `WakeWord::ABOUT_LENGTH`). L'application la
relie ainsi à ses propres objets, et sait plus tard ce qui a déjà été dit. Elle vérifie elle-même ces
noms : le paquet ne sait pas ce qui existe. Pour être reconnue, une chose porte donc son identifiant
dans le résumé.

Le paquet tient les bornes, chacune écrite au journal quand elle joue :

- **La nuit**, rien ne passe, sauf un moment `early`. Un mot dit la nuit ou avant le début de la
  journée attend son début (`WakeWord::$ringAt`).
- **L'écart** : deux regards pour une personne sont séparés de `WakeRules::$gap` minutes au moins
  (20 au départ ; nul : pas d'écart).
- **Une situation retenue** : `held` retient le réveil sans appel, avec sa raison, qui ne se répète
  pas au journal tant que rien ne change. Un résumé resté le même, lui, repart au modèle à chaque
  regard : c'est le modèle qui dit qu'il n'y a rien de neuf.
- **Les mots du jour** : au plus `WakeRules::$words` mots dits ou gardés par jour (3 au départ ;
  nul : pas de borne) ; au-delà, le geste n'est plus proposé, et une réflexion qui le choisit quand
  même est retenue.
- **Le plafond** : chaque étage s'estime avant son appel, sur ce qu'il va vraiment envoyer
  (consigne, message, définitions des outils, un token pour deux octets) et au prix du modèle qui
  servirait, et ne part que sous les plafonds, ceux de la personne compris. L'application n'a rien à
  déclarer ; `stepOutput` dit ce qu'un appel écrit d'ordinaire au plus, réflexion comprise (sans lui,
  tout ce qu'il a le droit d'écrire). Le tri se compte à `triageTokens` au moins. La réflexion entière
  s'estime à la plus chère des sept derniers jours pour ce réveil et cette personne, au plus à
  `thinkTokens` ; sans réflexion connue, à `thinkTokens` ; et jamais à moins que son premier envoi et
  l'étape qui décide ensuite. L'étape suivante se compte à `stepTokens` au moins ; chez Claude, ce
  qu'il dit avoir gardé en cache s'y compte au prix du cache, si les réglages le donnent, et le reste
  au prix de l'écriture en cache ; ailleurs, au plein tarif. Ses lectures épuisées, le dernier résultat
  d'outil lui dit de décider, plus rien ne s'ouvre, et elle a deux appels pour le faire. Ses outils
  restent offerts jusqu'au bout, sans quoi ses réflexions ne repartiraient pas au modèle. Une
  lecture de plus ne part que s'il reste, sous les plafonds, de quoi décider après elle : sinon le
  dernier résultat d'outil dit à la réflexion de décider avec ce qu'elle a lu. Si ce qu'elle vient de
  lire est trop gros pour qu'elle décide avec sous les plafonds, elle décide sans. Rien n'est gardé
  pour l'urgent.
  Un tri arrêté par un plafond s'écrit une fois par jour, et ne compte pas comme un regard.
- **Rien à contacter**, tant que les réglages ne coupent pas `contacts` : un mot qui porte un numéro,
  un courriel ou une adresse web ne part pas, pour
  qu'un texte piégé ne fasse pas appeler ou écrire quelque part au nom de l'assistant. Il revient une
  fois à la réflexion, qui le redit sans lui ; une date ou une période de deux années n'est pas un
  numéro.

Le réveil peut **prêter des mains** à la réflexion en implémentant aussi `LendsHands` : des
`WakeHand`, des gestes qui agissent (écrire une note), présentés comme des outils. Chaque main sert
au plus `WakeRules::$handCalls` fois par réflexion, et `ceilings.gestures.<nom>` fois par jour quand
les réglages le disent ; elle n'est pas prêtée quand la personne l'a interdite ou veut être
consultée, et ne fait plus rien après un texte venu du dehors (un cadre de `Fence` dans le résumé ou
dans un outil lu, ou `WakeSituation::$outside`) sans accord. Ce qu'elle a fait (`HandResult::$done`)
se dit à la personne : une réflexion qui agit sans rien dire le dit quand même, par
`LendsHands::telling()`, tant qu'un mot est permis.

Il peut **garder des mots** en implémentant aussi `KeepsWords` : la réflexion écrit le mot, et dit
quand il sonnera, à une heure (`at` : `HH:MM` aujourd'hui, ou `AAAA-MM-JJ HH:MM` un autre jour) ou
au départ d'un lieu (`leaving`, dont `place()` rend la clé), jamais les deux. Une heure passée est
refusée ; hors de la journée en cours, `day()` est demandé pour cette heure-là, et une heure qui
tombe dans la nuit de la personne est refusée aussi. Au plus `WakeRules::$waiting` mots attendent à
la fois (2 au départ ; nul : pas de borne). Un mot gardé sonne une seule fois, sans que l'assistant
se réveille (`KeepsWords::ring()`, qui reçoit ensemble ceux de la même personne) ; il tombe à la fin
de la journée où il devait sonner, quand ce dont il parle n'en a plus besoin (jugé par `falls()`),
quand la personne part la nuit, ou quand elle a coupé les réveils. `about()`
juge, avant de le garder, chaque chose dont il parle : le premier refus le retient. L'application
signale les départs par `TwoStageWaker::left($compte, $lieu)`. Les mots se gardent dans la table
`synapse_kept_word` ; une application qui les tient ailleurs nomme son service sous
`synapse.kept_words` (interface `KeptWords`).

`synapse:wake` fait passer les réveils à deux étages dont c'est l'heure, puis sonner les mots dont
l'heure est venue (`TwoStageWaker::run()` et `ring()`). Un événement que l'application voit (un
changement de lieu, des mails arrivés) réveille un réveil pour une seule personne par
`TwoStageWaker::wake($reveil, $compte, new WakeMoment('arrivee', 'tu viens d\'arriver au travail'))`.
`wake()`, `ring()` et `left()` prennent en dernier le moment du passage (`now`) : le journal, l'écart,
la nuit, les mots du jour et les mots gardés le suivent ; sans lui, c'est l'heure de l'horloge. Les
limites de dépense et de gestes gardent toujours leur horloge.

Le journal des initiatives garde, pour chaque passage, son moment, le verdict du tri et sa raison,
le geste choisi, l'empreinte de ce qu'il a vu et ce que les mains ont fait ; les issues y gagnent
« A posé une question », « A gardé un mot » et « Retenu » (« Rien de neuf » et l'urgence ne se
lisent plus que sur les passages d'avant la 0.34).
`Initiatives::since($compte, $depuis, $reveil)` relit les passages d'une personne, du plus récent au
plus ancien ; leur coût se lit par leur `run` dans le journal des appels (`CallLog::spentInRun()`).

Hors de toute requête, rien ne dit à l'application pour qui elle travaille : un service qui
implémente `ActsForAccount` (`run($compte, $travail)`) entoure chaque passage d'un réveil, simple ou
à deux étages, chaque mot gardé qui sonne et tout ce que l'assistant a programmé.

### Les tâches

Une tâche, c'est un usage (`Purpose`) vu depuis ce qui le lance. L'application déclare les siennes
dans un service qui implémente `TaskList` (il se range seul) ; l'onglet « Tâches » des pages de
suivi les montre, avec leur prochain passage, leurs tours, le niveau et le modèle que les réglages
leur donnent (« modèle propre » quand la tâche en nomme un) — pour une tâche à étages, chaque étage
dans l'ordre, « Répondre vite · niveau rapide · modèle, puis Avec les outils · niveau courant ·
modèle » —, et leurs appels et leur dépense sur la durée choisie (24 heures, 3 ou 7 jours). Une tâche
prend le titre et les besoins de son usage (`LabelledPurpose`, `NeedsAbilities`). Plusieurs tâches
peuvent servir le même usage, sous des noms différents : chacune a ses propres chiffres, un appel
comptant pour celle dont un déclencheur l'a lancé (pour la première déclarée quand aucun ne colle).
Les usages qu'aucune tâche ne déclare suivent dans la même liste.

```php
use ArnaudMoncondhuy\Synapse\{Task, TaskList, Trigger, Turns};

final class AppTasks implements TaskList
{
    public function tasks(): iterable
    {
        yield new Task(AppPurpose::NoteReading, [
            Trigger::event(NoteWritten::class, 'quand la personne écrit une note'),
            Trigger::cron('5 0 * * *', 'app:notes:lire', 'les notes restées sans lecture repartent'),
        ], Turns::one());
        yield new Task(AppPurpose::Wake, [Trigger::cron('*/5 * * * *', 'app:reveils:lancer')], Turns::upTo(8), about: 'Regarde la journée de la personne.');
        yield new Task(AppPurpose::Chat, [Trigger::event('synapse_chat_send', 'quand la personne écrit à l\'assistant')], Turns::rounds());
    }
}
```

- `Trigger::cron($expression, $commande, $phrase)` : une horloge, en expression cron de cinq champs
  (ou `@daily`, `@hourly`…), avec la commande que la crontab lance. L'onglet la dit en clair
  (« chaque jour à 0 h 05 », « toutes les 15 minutes, aux minutes 7, 22, 37 et 52 ») et donne son
  prochain passage, dans le fuseau de `tasks.timezone` (celui de PHP par défaut).
- `Trigger::every('PT6H')` : une horloge en intervalle, d'une minute à une semaine.
- `Trigger::event($nom, $phrase, $cas)` : un événement, sous le nom que le journal lui donne — la
  classe d'un message Messenger, la route d'une page ; le cas, facultatif, distingue deux raisons du
  même événement (voir « La carte »).
- `Turns::one()`, `Turns::upTo(6)`, `Turns::rounds()` : un seul appel, au plus tant, ou les
  allers-retours que les réglages donnent à la tâche.

**Bien nommer un déclencheur.** Il a deux noms, un pour chaque lecteur :

| | Pour qui | Ce qu'on y met | À éviter |
|---|---|---|---|
| Le nom (`$nom`) | le journal, qui le compare à la lettre | ce que le code porte vraiment : `ReadNote::class`, `synapse_chat_send`, `app:notes:lire` | un nom inventé, « message de la personne » : la carte montre alors deux lignes, l'une « rien vu », l'autre « Non déclaré » |
| La phrase (`$phrase`) | la personne qui lit la carte | le moment, vu de celle qui s'en sert : « quand la personne écrit à l'assistant » | un mot du code (« route », « message », « POST »), ou ce que fait la tâche, qui se dit dans `about` |

- La phrase commence par « quand », « à chaque », « trois minutes après »…, et tient en 40 signes
  avant sa première virgule, parenthèse, deux-points ou point-virgule : ce début est le titre sur la
  carte, la suite se lit dans la fiche.
- Un même événement qui lance deux tâches se déclare dans chacune, avec sa propre phrase ; la carte
  n'en fait qu'un nœud, qui prend le titre de la première.
- Un même événement qui lance une tâche pour deux raisons se déclare deux fois, avec un cas chacune.
- Un outil n'est pas un déclencheur : l'image dessinée pendant une réponse part de la page qui a
  reçu le message.
- Ce qui n'est ni une page, ni une commande, ni un message se nomme par `Origins::during()`, du
  geste qu'il fait (`SortMessage::class`), pas de l'écran où il se trouve.
- Ce que Synapse lance lui-même (`synapse_chat_send`…), Synapse le connaît : la carte lui donne une
  phrase sans vous. À vous de dire quelle tâche en part, dans ses déclencheurs ; une seule page de
  discussion suffit à la tâche qui y répond. L'onglet « Tâches » dit alors ce qui la lance, et votre
  phrase remplace celle de Synapse.

**Ce qu'elle envoie.** Un service qui implémente `TaskShowcase` rend, pour une tâche, un
`TaskSample` : ce qui part, la consigne, la forme de réponse, un exemple, le dernier message envoyé.
Le paquet n'en garde rien : l'application le tire d'où elle veut. L'onglet le montre replié. Une
consigne déclarée modifiable se montre d'elle-même : la fiche ne répète pas celle du `TaskSample`.

**Coller au code.** Les déclarations ne disent que ce que le code fait si un test de
l'application le vérifie :

```php
use ArnaudMoncondhuy\Synapse\Testing\TaskCheck;

$tasks = iterator_to_array(new AppTasks()->tasks(), false);

self::assertSame([], TaskCheck::againstCrontab($tasks, file_get_contents(__DIR__.'/../../crontab'),
    withoutAi: ['app:telephones:deconnecter-inactifs', 'cache:pool:prune']));
self::assertSame([], TaskCheck::againstMessages($tasks,
    array_map(fn (string $f): string => 'App\\Message\\'.basename($f, '.php'), glob(__DIR__.'/../../src/Message/*.php')),
    withoutAi: ['App\\Message\\PingDevice']));
```

`againstCrontab` signale une horloge qu'aucune ligne ne lance, ou à une autre heure, une ligne
qui ne lance aucune tâche déclarée sans que sa commande soit dite sans IA, et une commande dite sans
IA qu'aucune ligne ne lance ; `againstMessages` fait de même avec les messages. Chaque écart est une
phrase ; une liste vide veut dire que tout colle.

**Le paquet peut faire passer une tâche horloge.** Un service qui implémente `TaskRunner` (son
`task()` rend le nom de la tâche, son `run($creneau)` la fait) laisse `synapse:tasks:run` la lancer
à chaque créneau de ses horloges, une seule fois par créneau, même avec plusieurs serveurs (table
`synapse_task_pass`). Sa ligne de crontab doit alors partir : `TaskCheck::againstCrontab(..., runners: ['nom'])`
la signale. Rien n'y oblige : une application garde sa crontab telle quelle.

### Les consignes modifiables

Une consigne, c'est le texte que l'application donne au modèle pour lui dire quoi faire. Déclarée dans
un service qui implémente `PromptList` (il se range seul), elle se lit et se modifie depuis la fiche de
sa tâche. Le texte du code reste l'origine : il sert tant que personne n'a rien changé, et l'on y revient
d'un bouton.

```php
use ArnaudMoncondhuy\Synapse\Prompt;
use ArnaudMoncondhuy\Synapse\PromptList;
use ArnaudMoncondhuy\Synapse\PromptVariable;

final class AppPrompts implements PromptList
{
    public function prompts(): iterable
    {
        yield new Prompt(
            'devis',
            'Consigne du devis',
            'Tu prépares le devis de {{ client }}. Pour l\'enregistrer, appelle save_quote.',
            AppPurpose::Quote,
            variables: [new PromptVariable('client', 'le nom du client', 'Mme Durand')],
            keeps: ['save_quote'],
            advice: 'demandez un devis d\'essai, et vérifiez qu\'il s\'enregistre.',
        );
        yield new Prompt(
            'devis.rappel',
            'Rappel du devis en cours',
            'Un devis est déjà commencé : complète-le au lieu d\'en refaire un.',
            AppPurpose::Quote,
            when: 'quand un devis est commencé',
        );
    }
}
```

L'appel prend le texte qui sert, par le service `Prompts` :

```php
Message::forSystem($this->prompts->text('devis', ['client' => $quote->client]))
```

- **En plusieurs morceaux.** Une consigne assemblée par le code se déclare morceau par morceau, dans
  l'ordre où ils partent ; `when` dit quand un morceau part, et c'est toujours le code qui en décide.
  Les blancs du début et de la fin restent ceux du code : un morceau modifié ne se colle pas au suivant.
- **Les variables** s'écrivent `{{ nom }}`, en minuscules. Le code donne une valeur à chacune de celles
  qu'il déclare, même que le texte n'emploie pas : la personne peut alors l'ajouter. Une valeur ne se
  relit jamais comme une consigne à variables ; elle reste, pour le modèle, du texte de la consigne : ce
  qui vient du dehors s'encadre comme ailleurs (`Fence`, `OutsideText`).
- **`keeps`** nomme les mots dont le code dépend, comme le nom d'un outil. Un texte qui les perd, ou qui
  perd une variable du texte du code, ne s'enregistre qu'une fois confirmé. Une variable inconnue, un
  texte vide ou de plus de 60 000 signes (`Prompt::LONGEST`) est toujours refusé.
- **`advice`** dit quoi faire après un changement ; l'écran le rappelle une fois le texte enregistré.
- **`tasks`** nomme les tâches qui envoient la consigne, quand plusieurs partagent son usage.

`Prompts::text()` nomme aussi la consigne dans ce que lit l'appel (voir « Ce que lit chaque appel ») :
inutile de l'entourer de `Brief::part()`. Une valeur courte, sur une ligne, compte dans sa phrase ; un
bloc, ou un texte déjà nommé, se mesure à part.

**À l'écran.** « Modifier » ouvre la consigne dans une fenêtre plein écran : le texte, ses variables, un
aperçu avec les exemples, ce qui la sépare du texte du code, et les trente dernières versions, chacune
avec sa date, son auteur et sa raison. Les variables et les mots de `keeps` ressortent dans le texte ; un
clic sur l'un d'eux, dans la liste, l'ajoute à l'endroit du curseur, et la liste dit aussitôt lequel
manque. Un texte enregistré sert dès l'appel suivant, sans rien relancer. Quand une autre personne l'a
changée entre-temps, l'enregistrer demande de confirmer. Chaque version reste lisible de tous ceux qui
ouvrent ces pages : un mot de passe ou une clé n'a rien à y faire.
Il faut le droit des pages de suivi (`admin.role`) : qui change une consigne change ce que fait l'IA.
Les protections du paquet s'ajoutent après elle, et ne se modifient pas là.

**Quand le code change.** Un texte modifié passe toujours devant. Si le texte du code a changé depuis, la
fiche le dit et la fenêtre montre les lignes changées ; rien ne se reprend tout seul. Un texte modifié
qui emploie une variable que le code n'a plus ne sert pas : celui du code le remplace, et la fiche le
signale.

Chaque base a ses textes : ce qui se change en développement ne passe pas en production. Un texte qui
convient pour de bon se recopie dans le code ; l'enregistrer identique à celui du code revient à celui du
code. Si l'on recopie d'abord dans le code, la fenêtre dit que le code a repris ce texte, et propose d'y
revenir. Par le code, `Editing\PromptEditor` enregistre et rend de la même façon, par exemple pour
reprendre un texte que l'application gardait ailleurs. Les versions se rangent dans la table
`synapse_prompt_version`, ou dans le service nommé sous `synapse.prompt_store` (un `PromptStore`) ; dans
un test, `Testing\InMemoryPromptStore`.

### La carte

Chaque appel garde au journal ce qui l'a lancé (`Origin`) : la commande de la console
(`app:notes:lire`), le message en cours de traitement (sa classe), ou la route de la page, et ce qui
l'a lancé lui-même (`origin_parent`) — la commande qui a envoyé le message, ou la page. Il garde
aussi, par leur nom, les outils que l'appel offrait au modèle et ceux que le modèle a demandés. Le
journal ne garde que des noms, jamais un contenu.

Le paquet pose la commande et la page de lui-même. Pour les messages, l'application ajoute le
middleware à son bus ; un message envoyé pendant un travail emporte son nom jusqu'au worker :

```yaml
framework:
    messenger:
        buses:
            messenger.bus.default:
                middleware:
                    - ArnaudMoncondhuy\Synapse\Bridge\Messenger\OriginMiddleware
```

Ce qui n'est ni une commande, ni un message, ni une page se nomme par `Origins::during()` ; le cas
précis d'un déclencheur qui en a plusieurs, par `Origins::mark()` :

```php
$origins->during(SortMessage::class, fn () => $this->sort($text));

// dans le traitement d'un réveil, une fois son moment connu
$origins->mark($moment->name);
```

La recherche par le sens nomme elle-même son empreinte, `GatewayMemoryEmbeddings::SEARCH_ORIGIN`,
sous ce qui l'a demandée.

La vue « Carte » de l'onglet « Tâches » rapproche chaque appel d'un déclencheur de sa tâche : un événement du même nom et
du même cas (`Trigger::event(WakeUp::class, 'quand tu changes de lieu', case: 'place_change')`), puis
un événement du même nom qui ne précise pas de cas, puis l'horloge dont la commande a lancé l'appel,
ou a envoyé le message qui l'a lancé. Il dessine les liens que le code déclare, en trait plein
quand ils ont servi et en pointillé sinon, et en rouge ceux qui ont servi sans être déclarés ; il
liste ces écarts (un usage qu'aucune tâche ne déclare, une origine qu'aucun déclencheur de la tâche
ne nomme, un appel parti sans origine), et donne une fiche à chaque déclencheur ; celle de chaque
tâche est dans la liste de l'onglet, où la carte renvoie :
ses passages (une réponse ou un réveil de plusieurs appels compte une fois), ses appels, sa dépense,
ses modèles, les outils demandés et ceux offerts sans jamais servir. Les appels d'avant la 0.36,
sans origine, se rangent à part et ne sont pas des écarts.

**Chacun déclare ce qu'il lance** : l'application ses pages, ses commandes et ses messages, Synapse
les siens. Synapse connaît d'office (`Bridge\Web\OwnTrigger`) ce qu'il lance dans toute application
qui l'installe ; la carte le montre dès qu'il a servi, sous sa phrase et l'étiquette « Synapse » :

| Ce qui lance | Son nom au journal |
|---|---|
| La fenêtre de discussion : écrire, donner ou refuser un accord, relancer, lire à voix haute | `synapse_chat_send`, `synapse_chat_decide`, `synapse_chat_retry`, `synapse_chat_speech` |
| L'API : les mêmes gestes, et réécouter une réponse | `synapse_api_send`, `synapse_api_decide`, `synapse_api_retry`, `synapse_api_speak`, `synapse_api_voice` |
| La réponse faite en fond, dans un worker | la classe `AnswerInBackground` |
| La recherche dans la mémoire | `synapse:memory-search` |
| Les réveils, les tâches prévues, le banc d'essai | `synapse:wake`, `synapse:tasks:run`, `synapse:bench` |

Une tâche de l'application qui en part sans le déclarer est un écart, comme ailleurs : un outil appelé
pendant une réponse peut en lancer une autre, et c'est à l'application de le dire. Trois cas n'en sont
pas :

- **la tâche qui répond dans la discussion** : déclarer une de ces pages (`synapse_chat_send`, par
  exemple) vaut pour toutes les réponses — écrire, donner un accord, relancer, par la fenêtre, par
  l'API ou en fond — et pour ce que l'assistant y programme ;
- **ce que Synapse appelle de lui-même** pendant une réponse, sous l'usage que les réglages lui
  donnent : `image_purpose`, `research_purpose`, `summary_purpose`, `title_purpose`, `memory.purpose` ; et
  `tasks.purpose`, pour ce que l'assistant programme ;
- **là où Synapse est seul à appeler l'IA** : lire à voix haute, chercher dans la mémoire, le banc
  d'essai.

L'usage doit tout de même avoir sa tâche déclarée. Une application qui répond par son propre message,
au lieu de ces pages, le déclare aussi sur les tâches que Synapse appelle pendant la réponse ; et, si elle
lance `synapse:tasks:run` sans régler `tasks.purpose`, elle déclare cette commande sur la tâche qui fait
ce que l'assistant programme. Le journal ne distingue pas un
usage que Synapse appelle de lui-même du même usage appelé par un outil de l'application : ce second
cas ne se signale pas.

Une tâche qui distingue les cas d'une de ces pages (`Origins::mark()`) les nomme tous : chaque cas
paraît à part, et un cas qu'elle ne nomme pas est un écart.

#### Ce que lit chaque appel

Chaque appel garde aussi ce qu'il a donné à lire au modèle, morceau par morceau : le nom et la
taille de chaque morceau, en signes, et le nombre d'éléments qu'il porte quand l'application le
dit ; jamais son texte. Un appel refusé par un plafond garde ce qu'il aurait donné à lire.

L'application nomme ses morceaux là où elle les écrit. `Brief::part()` rend le texte tel quel :

```php
$notes = $this->brief->part('Les notes', implode("\n", $lines), \count($lines));
$messages = new MessageBag(
    Message::forSystem($this->brief->part('Consigne du tri', self::ROLE)),
    Message::ofUser("Les notes à trier :\n".$notes),
);
```

La porte retrouve chaque morceau dans ce qui part, à la lettre : un morceau se nomme dans sa forme
finale, après ce qui le retouche (un secret masqué, un nom remplacé), mais les blancs qui
l'entourent ne comptent pas. Un morceau logé dans un autre compte dans les deux : on nomme alors à
part le texte qui l'entoure. Ce qu'aucun
morceau ne couvre compte comme non décrit, sauf les blancs qui séparent deux morceaux. Synapse
nomme lui-même ses propres consignes (le premier tri d'un réveil, le passage rapide, le résumé, un
pas de travail…), la consigne de chaque main d'un réveil, ce que la personne a écrit dans une
discussion, ce qu'un outil a rendu, les réponses d'avant et les fichiers joints ; ces noms
commencent par `Brief::OWN` et se lisent sans ce début. Les morceaux s'oublient au passage suivant
(une page, une commande, un message).

Dans l'onglet « Tâches », la fiche de chaque tâche dit ce qu'elle lit en moyenne par appel : ses
consignes modifiables dans leur ordre, puis le reste du plus gros morceau au plus petit, avec la part
non décrite (« Texte sans nom ») ; sur la carte, « Qui lit quoi » liste chaque
morceau avec les tâches qui le lisent. Deux écarts s'y ajoutent : une tâche dont plus d'un dixième de ce qu'elle
donne à lire n'est pas nommé (`MapScreen::UNDESCRIBED_SHARE`), et un appel qui ne garde rien de ce
qu'il a lu, après le premier qui l'a fait.

#### Ce que chaque tâche écrit et enchaîne

Une tâche dit ce qu'elle écrit, et ce que son passage envoie à la suite :

```php
yield new Task(AppPurpose::NoteReading, [Trigger::event(ReadNote::class, 'à l\'arrivée d\'une note')],
    launches: [WakeUp::class, Rethink::class],
    writes: ['l\'échéance, le lieu et le titre de la note'],
);
```

Le journal garde, pour chaque appel, ce qui a envoyé son origine (voir « La carte ») : un appel
dont l'origine a pour parent le passage d'une tâche (un message ou une commande de ses
déclencheurs) est une suite de cette tâche. « Ce qui s'enchaîne » liste les suites vues sans
qu'aucune tâche de ce passage ne les déclare (un écart), celles qui ont servi, puis celles que le
code déclare sans que le journal les ait vues ; la fiche de chaque tâche dit ce qu'elle écrit et
ce qu'elle enchaîne. Ce qu'une tâche écrit n'est pas comparé au journal, qui ne le voit pas : ce
sont les mots du code.

La frise montre, pour chaque tâche qui a servi, ses appels sur la période, en cases d'une heure
sur 24 heures, de trois heures sur 3 jours et de six heures sur 7 jours. Les jours se comptent
entiers, celui d'aujourd'hui compris, à l'heure du fuseau. Une case survolée dit son heure, ses appels et leur coût.

### Ce que l'assistant programme

Avec l'outil commun `schedule_task`, l'assistant programme une tâche qu'il fera plus tard, seul : une
fois à une heure dite (« reviens vérifier demain à 9 h si le colis est arrivé »), ou à intervalles
réguliers. Elle est gardée dans la table `synapse_scheduled_task` (à créer par une migration),
montrée dans l'onglet « Tâches » avec qui l'a demandée, sa conversation et son prochain passage, et
sur `/assistant/reveils` pour la personne ; un bouton l'arrête, à l'une comme à l'autre — la
personne n'arrête que les siennes.

```yaml
synapse:
    common_tools: [schedule_task]
    tasks:
        timezone: Europe/Paris   # l'heure que l'assistant lit et écrit ; celle de PHP par défaut
        per_day: 10              # tâches programmées par personne sur vingt-quatre heures
        active: 20               # tâches en cours par personne
        shortest_interval: 60    # en minutes : pas plus souvent
        purpose: ~               # l'usage sous lequel toute tâche passe ; nul, celui de la réponse qui l'a programmée
        instructions: ''         # la consigne de l'application, avant celle du paquet
```

Une tâche est toujours celle de la personne de la réponse : le compte vient du contexte, jamais du
modèle. Elle passe à son nom, avec les droits qu'elle prête et **en lecture seule**, comme un
réveil : elle ne voit donc pas `schedule_task`, et n'en programme jamais d'autres. Une réponse qui
a lu un texte venu du dehors ne programme rien sans l'accord de la personne, tant que les réglages ne
coupent pas `outside_approval`. Chaque passage tombe sous
les limites de dépense et s'inscrit au journal des initiatives. Ce que dit la tâche arrive dans la
conversation où elle a été programmée ; quand celle-ci est à la corbeille, en pause ou attend un accord,
dans une conversation neuve « Programmé : … ». Un service qui implémente `TaskDelivery` prévient en
plus la personne (une notification).

`synapse:tasks:run`, lancé **chaque minute**, fait passer ce qui est dû :

```
* * * * * cd /app && php bin/console synapse:tasks:run
```

Un verrou empêche deux passages de se chevaucher sur une machine, et chaque tâche est prise en base
avant de partir : elle ne part jamais en double. Une tâche prise puis interrompue par une panne ne
repart pas — une fois de moins plutôt qu'une fois de trop. Les passages manqués pendant un arrêt ne
se rattrapent pas un à un : un seul passage, puis la grille reprend.

### Un travail suivi, pas à pas

Quand la personne confie un travail qui prend plusieurs heures ou plusieurs jours (« préviens-moi
quand le colis arrive », « trouve-moi trois devis »), l'application en garde la liste, la file,
l'état et l'écran. `Schedule\WorkStep`, service public, en fait **un pas** :

```php
$outcome = $step->take(new Work(
    purpose: Usage::Travail,
    account: $compte,
    title: 'Le colis',
    instruction: 'Regarder si le colis est arrivé.',
    until: 'le colis est livré',       // facultatif : ce qui dit que c'est fini
    step: 3,
    notes: $notesDesPasDAvant,         // de la plus ancienne à la plus récente
    manner: 'Tu es l\'assistant d\'Anne. Tutoie-la.',
));
```

`WorkOutcome` rend `state` (`WorkState`), `words`, ce que la personne lit, et selon l'état :

- `Done` : le résultat ;
- `Still` : une phrase sur où il en est, `notes` à garder pour le pas suivant, et `nextAt`, quand le
  faire. Avec `postponed`, une limite de dépense l'a remis à plus tard — le lendemain pour un plafond
  du jour — : le pas n'a pas compté ;
- `Waiting` : la seule chose qu'il attend d'elle. Sa réponse se donne au pas suivant dans
  l'instruction, et non dans les notes, que l'assistant ne suit pas ;
- `Failed` : pourquoi cela ne se fera pas.

Le pas a les outils d'une tâche programmée : ceux de lecture que la personne prête, la
recherche sur internet quand l'application offre `search_web`, et aucun qui écrit. Il finit par l'outil « conclude » ; sans lui, le travail
n'est jamais dit fait : il est `Still`, et ce que l'assistant avait écrit passe en notes. Les notes
peuvent recopier un mail ou une page : le pas suivant les lit comme une donnée à vérifier.
`WorkRules` règle les bornes : le pas suivant entre une heure et sept jours, 8 outils ouverts par
pas, la longueur des mots et des notes. Les secrets se masquent dans ce qui entre et ce qui sort.

Une panne du fournisseur remonte en exception : la file de l'application décide de réessayer. Le
nombre de pas d'un même travail est aussi à borner par l'application.

Pour un essai sans IA : `new ScriptedPlatform([new ToolCall('1', 'conclude', ['state' => 'done', 'text' => 'Fait.'])])`.

### Ce qui est prévu pour une personne

`Schedule\Upcoming` (service public) rend tout ce qui va se passer seul pour un compte, en une
liste : les tâches programmées et les mots gardés du paquet, et ce que l'application annonce.

```php
foreach ($upcoming->of($compte) as $prevu) {   // list<Planned>, le plus proche d'abord
    $prevu->title;      // son nom
    $prevu->at;         // sa prochaine heure, ou nul ; $timing->moment($prevu->at, $now) la dit en mots
    $prevu->frequency;  // « chaque jour », « tous les 3 jours », ou nul pour une seule fois
    $prevu->leaving;    // la clé du lieu dont le départ le déclenche, ou nul
    $prevu->stoppable;  // si la personne peut l'arrêter
}

$upcoming->stop($compte, $prevu->source, $prevu->id);   // faux quand rien n'a été arrêté
```

L'application y ajoute ses rappels, ses veilles ou ses réveils par un service qui implémente
`PlannedSource` (`name`, `planned`, `stop`) ; l'interface suffit. `Trigger::inWords('P3D')` et
`Timing::describe()` écrivent une fréquence en français. Un mot gardé n'y est pas quand la personne
a coupé les réveils, ni une fois sa journée finie. Une source qui échoue fait échouer la liste : une
liste incomplète ne se donne pas pour complète.

## Ce que l'application appelle elle-même

Six pièces que l'application branche là où elle en a besoin, hors de la discussion.

### Le texte d'un fichier, sans IA

`FileText::of($octets, $format)` rend le texte d'un PDF qui en porte, ou d'un fichier `text/*`
(passé en UTF-8 s'il était en Windows-1252), nettoyé et coupé ; rien pour un PDF scanné ou un autre
format. Le PDF se lit par `pdftotext` (poppler, avec `symfony/process`) dans un processus à part :
sans l'environnement de l'application (aucune clé ne s'y lit), sous un compte sans droits quand le
serveur tourne en root, borné en pages, en caractères et en secondes.

```yaml
synapse:
    file_text:
        pages: 30        # pages lues au plus
        length: 30000    # caractères gardés au plus
        seconds: 5       # durée la plus longue
        chat: false      # vrai : un PDF joint à la discussion part au modèle en texte
        # service: …     # un autre lecteur (FileText) à la place de pdftotext
```

Avec `chat: true`, un PDF joint à la discussion (fenêtre ou API) dont du texte se tire part au
modèle en texte, sous son nom ; le fichier, lui, se garde tel quel avec le message.

### La transcription d'un son

`Agent\Transcriber::transcribe($audio, $contexte)` écrit mot pour mot ce que dit un vocal. L'appel
passe par la porte sous l'usage que nomme `synapse.transcription_purpose` (un rôle de texte dont les
besoins disent `audio`) : il se compte au journal et tombe sous les plafonds. Il rend un
`Transcript` (texte, modèle, jetons), ou rien quand rien ne se comprend.

### Les questions laissées à la personne

`Agent\QuestionQueue` tient les questions posées hors de la discussion, à montrer quand la personne
passe. Une seule attend à la fois par personne (`questions.open`), remises à plus tard comprises ;
une question déjà posée (même aux accents, à la ponctuation ou aux petits mots près) ne se repose
pas ; aucune ne demande un code ou un mot de passe ; elle tient en 500 caractères, avec deux à
quatre réponses toutes faites ou aucune. Elle expire après `questions.expire_days` jours.

```php
$question = $queue->ask($compte, 'Le garage, c\'est celui de la rue Haute ?', ['Oui', 'Non'], subject: 'note:12', reason: 'Pour ranger la note.');
$queue->shown($compte);              // celles à montrer maintenant
$queue->answer($compte, $id, 'Oui'); // une seule fois, et seulement pour sa personne
$queue->postpone($compte, $id, $demain);
$queue->dismiss($compte, $id);
$queue->withdraw($id, 'La note est faite.');
```

`ask()` lève `QuestionRefused` quand la question ne se pose pas, et dit pourquoi ; `refusal()` le
dit sans poser. Ce que l'application pose seule se compte comme le geste `leave_question`, que les
limites bornent (`ceilings.gestures.leave_question`). L'outil commun `leave_question` laisse
l'assistant en poser une pour la personne de la réponse.

### Le recalcul unique après une rafale

Quand dix changements arrivent coup sur coup, `Bridge\Messenger\BurstDispatcher` fait faire le
travail une seule fois, par le dernier message, après un temps de calme :

```php
$bursts->dispatch(new RecalculerLaJournee($compte), key: 'journee:'.$compte, seconds: 30, longest: 300);
```

Le message part vers un transport asynchrone qui sait attendre ; seul le dernier d'une même clé est
traité. Une rafale qui dure plus de `longest` secondes laisse passer un message en route. Un
message redonné après un échec passe toujours. Il faut ajouter le middleware au bus :

```yaml
framework:
    messenger:
        buses:
            messenger.bus.default:
                middleware:
                    - ArnaudMoncondhuy\Synapse\Bridge\Messenger\BurstMiddleware
```

### Qui a fixé quoi

`FieldOrigins` garde, champ par champ, qui l'a fixé : la personne (`SetBy::Person`), l'assistant
(`SetBy::Assistant`) ou un service relié (`SetBy::Connector`). L'application la range où elle veut
(`toArray()`, `fromArray()`), avec ses propres mots déjà en base. La règle,
`mayWrite($champ, $qui, $vide)` : l'assistant n'écrit un champ que s'il l'a fixé lui-même, ou s'il
est vide et que personne ne l'a fixé ; ce que la personne ou un service a fixé, même vide, il n'y
touche pas. La personne et un service relié écrivent toujours.

`Agent\Authorship::current()` dit qui agit : un service relié pendant un appel du serveur MCP,
l'assistant pendant une réponse, la personne sinon. Un même outil sert donc les trois sans le
savoir.

### Les agents du serveur MCP

À chaque appel du serveur MCP, `Bridge\Mcp\AgentWatch` note l'agent (le client OAuth du jeton, ou
ce que dit un service `McpCallAgent` de l'application), son adresse et l'heure (table
`synapse_mcp_agent_address`). `McpAgents::latest()` rend le dernier passage de chaque agent. Un
agent connu qui appelle d'une adresse nouvelle prévient : un avertissement au journal, et le
service `McpAgentAlerts` de l'application s'il existe (une notification). Son premier appel ne
prévient pas. Une adresse s'oublie après `mcp_agents.days` jours sans passage (90 par défaut).

## Les consignes du serveur MCP

Un agent lit à la connexion ce que le serveur dit de lui-même. L'application écrit son texte sous
`synapse.mcp_instructions` ; le paquet y ajoute la liste des fiches de méthode (quand `read_guide`
est offert), chacune avec la ligne qui dit quand l'ouvrir, puis les protections. La fabrique du
serveur passe par `ServerInstructions::fit` :

```yaml
# config/services.yaml
mcp.server.atelier.builder.instructed:
    class: Mcp\Server\Builder
    decorates: 'mcp.server.atelier.builder'
    factory: ['@ArnaudMoncondhuy\Synapse\Bridge\Mcp\ServerInstructions', 'fit']
    arguments: ['@.inner']
```

Une fiche peut commencer par un en-tête entre deux lignes `---`, avec `title:` et `when:` : sa
ligne `when:` dit alors quand l'ouvrir, à la place de sa première ligne. Une application qui
change des mots au moment de donner consignes et fiches — le nom choisi pour l'assistant à la
place de `%assistant%` — ou qui ajoute une précision après la liste des fiches déclare un service
`ArnaudMoncondhuy\Synapse\ServerWording` (`words()`, `addendum()`).

Le serveur MCP sert les outils avec le paquet `symfony/mcp-bundle` 0.15 et `mcp/sdk` 0.9. Un
refus qu'un outil écrit pour le client (`Mcp\Exception\ToolCallException`) lui parvient tel
quel ; toute autre panne se dit en français, sans son message technique. Le compte d'un appel —
celui que les outils reçoivent par `#[FromContext(FromContext::ACCOUNT)]`, que le relevé garde et
que la limite par minute compte — est la personne du jeton, sauf quand l'application déclare un
service `ArnaudMoncondhuy\Synapse\McpCallAccount` qui le dit autrement.

Les mêmes fiches deviennent une compétence pour claude.ai, à téléverser dans ses réglages :

```sh
bin/console synapse:guides:skill atelier "Méthodes pour travailler dans l'atelier avec les outils de son connecteur." -o var/atelier-skill.zip
```

## Brancher un connecteur

Un connecteur comme celui de claude.ai n'a besoin que de l'adresse du serveur MCP : il s'inscrit
seul, demande l'accord de la personne, puis appelle les outils en son nom, avec ses droits. Il
faut les paquets `league/oauth2-server-bundle` et `symfony/rate-limiter` ; le serveur OAuth est coupé tant que
l'application ne l'allume pas.

```yaml
# config/packages/synapse.yaml
synapse:
    mcp_server: true
    mcp_oauth:
        application: 'Atelier du Pont' # le nom que la personne lit sur l'écran d'accord
        # callbacks: les adresses de retour admises (claude.ai et claude.com par défaut)
        # scopes: ['mcp']               # celles de league_oauth2_server.scopes.available
        # resource_route: 'mcp'         # la route du serveur MCP

# config/routes/synapse.yaml — sans préfixe : la découverte vit à la racine du domaine
synapse_oauth:
    resource: '@SynapseBundle/config/routes/oauth.php'
league_oauth2_server:
    resource: '@LeagueOAuth2ServerBundle/config/routes.php'
    prefix: /oauth
```

Côté sécurité, le serveur MCP a son pare-feu, sans état, gardé par
`Bridge\Oauth\TokenAuthenticator` ; `/oauth/authorize` demande une personne connectée ;
la découverte, `/oauth/register` et `/oauth/token` sont publics. Le jeton de sécurité porte les
portées accordées sous `TokenAuthenticator::SCOPES`.

Ce qui est tenu : seules les adresses de retour admises s'inscrivent, au caractère près ; les
inscriptions se freinent par adresse IP (`registrations_per_hour`, 10 par défaut) ; une demande
sans défi PKCE (S256) est refusée sans écran ; le code ne part qu'après « Autoriser » sur un
écran qu'aucune autre page ne peut encadrer, avec un jeton CSRF ; un appel sans jeton valide
reçoit un 401 dont l'en-tête dit où demander l'accord. Le secret d'un client se garde haché.

## Les serveurs MCP distants

L'assistant se sert aussi des outils d'autres serveurs MCP — une autre application, Home
Assistant —, en HTTP « streamable ». L'application les déclare sous `mcp_clients` (il faut le
paquet `symfony/http-client`) :

```yaml
synapse:
    mcp_clients:
        budget:                                   # son nom : minuscules, chiffres, « _ »
            url: '%env(BUDGET_MCP_URL)%'          # https://… (http:// sur le réseau de l'application)
            title: 'Budget'                       # son nom lisible ; par défaut, son nom
            permission: ROLE_USER                 # le droit de ses outils, ou « anyone »
            places: [discussion, reveil]          # quand l'application place ses outils ; jamais « mcp »
            # prefix: 'budget_'                   # devant le nom de chaque outil ; par défaut, « <nom>_ »
            # contacts: false                     # courriels et téléphones de ses réponses, masqués
            # timeout: 10                         # secondes d'attente d'un échange
            # list_for: 300                       # secondes de garde de sa liste d'outils
            # max_bytes: 10000000                 # la plus grande réponse lue
    # mcp_credentials: App\Mcp\McpKeys           # par défaut, le service nommé McpServerCredentials
```

Une adresse écrite en toutes lettres se vérifie au démarrage ; une adresse tirée de
l'environnement se vérifie au premier échange : ni https:// ni http://, le serveur est absent,
avec un avertissement au journal, comme un serveur en panne (0.17.1).

Une clé se donne dans un en-tête (ci-dessous), jamais dans l'adresse : le paquet n'écrit que le nom
du serveur, mais le client HTTP de Symfony note au journal, au niveau « info », l'adresse entière de
chaque demande.

Le paquet ne garde aucun secret : à chaque échange, il demande à l'application les en-têtes qui
ouvrent le serveur pour la personne de la réponse, par un service qui implémente
`ArnaudMoncondhuy\Synapse\McpServerCredentials`. Il rend nul quand cette personne n'y a pas accès :
le serveur ne lui montre alors aucun outil.

```php
final readonly class McpKeys implements McpServerCredentials
{
    public function headers(string $server, ?string $account): ?array
    {
        $token = $this->vault->tokenOf($server, $account);   // le coffre de l'application

        return null === $token ? null : ['Authorization' => 'Bearer '.$token];
    }
}
```

Ses outils deviennent des outils de l'assistant (`budget_read_month`), avec le schéma que le
serveur leur donne, et passent par les mêmes gardes : le droit de leur serveur, les options
coupées par leur nom, les limites de gestes. `ToolPlaces::in('discussion')` rend `server:budget`
pour un serveur placé là, ce que l'assistant comprend comme tous ses outils. Ce qu'ils rendent est
un texte venu du dehors : après lui, un geste attend l'accord (`outside_approval`). Un outil que son serveur n'annonce
pas en lecture seule (`readOnlyHint`) attend lui-même l'accord de la personne ; l'application en
décide autrement par `Approvals` (`ApprovalQuestion::$server` nomme le serveur). Un réveil ne voit
que ceux qui lisent. La liste des outils se garde `list_for` secondes, par personne (dans
`cache.app` quand il existe) ; un serveur qui ne répond pas n'a plus d'outils pendant 30 secondes,
avec un avertissement au journal, et la réponse continue sans lui ; un appel qui échoue se dit au
modèle en une phrase. Chaque appel s'inscrit au relevé des appels MCP avec son serveur (colonne
`server`), et ne compte pas dans la limite par minute du serveur de l'application. Ces outils ne
sont jamais redonnés par le serveur MCP de l'application.

**Lire un outil distant depuis le code**, sans modèle : le service `Bridge\Mcp\RemoteTools`, présent
dès qu'un serveur est déclaré, rend ce que l'outil a rendu — son contenu structuré, sinon son texte,
décodé quand c'est du JSON.

```php
$month = $this->remoteTools->read('budget', 'read_month', ['month' => '2026-12'], $userId);
```

Sans compte, c'est celui de la réponse en cours, sinon celui d'`ActingAccount`. L'appel a les gardes
de ceux de l'assistant : les en-têtes de `McpServerCredentials`, `timeout`, le relevé des appels MCP,
le droit du serveur (pour un compte, celui que l'application prête par `LendsRights` ; sans compte,
celui de la personne connectée), l'outil coupé dans les réglages. Personne n'étant là pour accepter,
seul un outil annoncé en lecture seule est appelé, et pas quand la personne l'a réglé sur « Bloqué »
ou « Toujours demander ». Ce qui ne donne rien lève `RemoteToolFailed`, dont `reason` dit pourquoi
(`absent`, `refused`, `unreachable`, `error`) ; un nom de serveur que l'application ne déclare pas
lève `InvalidArgumentException`. Les limites d'actions (`ceilings.gestures`) et les accords
qu'exige l'application (`Approvals`) ne valent que pour l'assistant. Le résultat est un texte venu du dehors, secrets et
contacts compris : s'il part ensuite à un modèle, il se met dans un `Agent\OutsideText`.

Un service de clés (`McpServerCredentials`) qui dépend, même de loin, du code qui lit par `RemoteTools`
forme une boucle que Symfony refuse : il reçoit ce code par un chargement différé
(`#[Autowire(lazy: true)]`).

### Les serveurs qu'une personne ajoute

Une personne peut brancher elle-même un serveur MCP, pour son seul compte. Éteint par défaut ; il
faut `symfony/http-client`, et la table `synapse_added_server` :

```yaml
synapse:
    added_servers:
        enabled: true
        permission: ROLE_USER                     # le droit de leurs outils, ou « anyone »
        places: [discussion]                      # quand l'application place ses outils ; jamais « mcp »
        internal: ['http://192.168.1.20:8123']    # adresses internes permises, origine entière
        application: 'Mon assistant'              # le nom présenté aux services qui l'inscrivent
        # seal: App\Security\TokenSeal            # par défaut, le service nommé SecretSeal, sinon celui du paquet
        # per_person: 20
        # contacts: false                         # courriels et téléphones de ses réponses, masqués
        # timeout: 10                             # secondes, tout l'échange compris
        # max_bytes: 2000000                      # la plus grande réponse lue
        # list_for: 300                           # secondes de garde d'une liste d'outils
```

Le paquet ne fournit pas l'écran : l'application le dessine sur `Bridge\Mcp\ServerConnections`.

```php
$server = $connections->add($account, 'Maison', 'https://maison.example/mcp');

// Par une clé (« Authorization: Bearer … », ou un autre en-tête en quatrième argument) :
$check = $connections->useKey($account, $server->id, $key);

// Par OAuth : envoyer la personne à cette adresse…
$url = $connections->authorize($account, $server->id, $callback);
// … puis, sur la page de retour ($callback), dans sa session :
$check = $connections->complete($account, $state, $code, $iss);

$connections->of($account);                   // ses serveurs, sans aucun secret : de l'adresse, « https://hôte »
$connections->test($account, $server->id);    // l'essaie ; suffit pour un serveur ouvert à tous
$connections->remove($account, $server->id);  // oublie ses clés et les choix faits pour ses outils
$connections->removeAll($account);            // tous à la fois ; un compte qui disparaît : AccountEraser, ci-dessous
```

`ServerCheck` dit si le serveur sert (`works()`), ses outils, sinon pourquoi, en une phrase. Ce qui
n'aboutit pas lève `AddedServerRefused` : son message se montre tel quel, `reason` dit la sorte. Avec
`CLIENT_NEEDED`, le service n'inscrit pas l'application tout seul : l'écran demande l'identifiant et
le secret, et les passe à `authorize()`. Le compte est toujours celui de la session, jamais une
valeur de l'adresse ; la page de retour s'ouvre donc dans une session connectée du même compte, dans
le quart d'heure. Le nom d'un serveur et de ses outils est un texte venu du dehors, à échapper.

- **À son compte seul** : ses outils (`own_maison_…`) et la garde de sa liste ne servent que lui.
- **Les secrets** — l'adresse entière, la clé, les jetons — sont chiffrés par `SecretSeal`. Ils ne
  sont ni rendus, ni au journal, ni dans une erreur, ni donnés au modèle. Le sceau du paquet se tire
  de `kernel.secret` : le changer demande à chacun de tout reconnecter.
- **L'adresse** est publique et en `https://`, sauf celles d'`internal`. Son nom se résout une fois,
  toutes ses machines sont vérifiées, et la connexion va à la machine vérifiée. Aucune redirection
  n'est suivie, aucun proxy n'est pris. L'adresse qu'un service public donne pour son OAuth ne mène
  jamais au réseau de l'application, même à une adresse d'`internal`.
- **OAuth** : découverte (RFC 9728, RFC 8414, OpenID), inscription automatique (RFC 7591), PKCE
  `S256` exigé, jeton demandé pour ce seul serveur (RFC 8707), renouvelé avant son terme. Un
  renouvellement refusé passe le serveur à `AddedServerState::Expired` : il est à reconnecter.
- **Ses outils** passent par les mêmes gardes que ceux d'un serveur déclaré, choix de la personne
  outil par outil compris. Leurs descriptions sont nettoyées, bornées, et présentées au modèle comme
  une donnée ; au plus 100 outils par serveur. `ToolPlaces::in()` rend `server:added-by-person`.

Le retrait efface le jeton sans le révoquer chez le service. Pour les tests de l'application :
`Testing\InMemoryAddedServers`, sous `synapse.added_servers.store`.

## Un compte qui disparaît

Quand l'application supprime un compte, elle le fait oublier au paquet d'un seul appel :

```php
use ArnaudMoncondhuy\Synapse\Bridge\Doctrine\AccountEraser;

// $account : le compte tel que l'application le donne au paquet
$connection->transactional(fn () => $eraser->erase($account));
```

Dans cet ordre : fermer l'accès au compte, appeler `erase()`, puis supprimer sa ligne et sa clé de
chiffrement. Un écouteur de `ConversationRemoved` lit les messages du fil pour retrouver ses fichiers :
sans la clé, ils lui arrivent illisibles. S'il ne lit que ce que la personne connectée a le droit de
voir, lui faire suivre le compte du fil. De même, si l'`EvidenceResolver` de l'application ne répond
que pour le compte connecté, appeler `erase()` en agissant pour ce compte : ce qu'il retient s'efface.
Un écouteur qui échoue arrête l'appel et garde son fil : dans
une transaction, tout revient, et l'appel se rejoue en entier.

- **S'effacent** : ses tâches programmées, qui ne passent donc plus ; ses fils, corbeille comprise,
  avec leurs messages et leurs fichiers (`ConversationRemoved` part pour chacun) ; ses faits, ses
  notes et ses morceaux de mémoire ; ses questions, réponses gardées, réveils et mots gardés ; ses
  choix d'outils et d'options ; ses serveurs ajoutés (`removeAll` compris) ; les traces de ses
  appels ; le compte de ses gestes limités.
- **Restent, sans le compte** : le journal des appels et ses coûts, le relevé MCP, les manques
  signalés, les adresses des agents MCP, les tâches d'un autre qu'il avait arrêtées, et les versions
  des réglages et des consignes, dont l'auteur devient « un compte effacé ».
- **Une note ou un fait partagé par un sujet** reste à ceux qui le lisent, sans son auteur : plus
  personne ne l'oublie depuis la page des notes. Son raisonnement et le texte de ses preuves, qui
  citent la personne, s'effacent. Celui que les autres ne lisaient pas s'efface : fermé, écarté, encore
  une piste, ou tiré d'une source qui ne se confie plus (`EvidenceResolver::withholds()`).

Rien d'un autre compte ne change, tant que la base distingue les deux identifiants (une base MySQL qui
ignore la casse ou les accents prend « rene » et « René » pour un seul). L'appel se rejoue sans dommage, et finit un effacement interrompu ;
une table absente ne l'arrête pas. Une réponse en train de se faire peut encore écrire une ligne après
lui : fermer d'abord le compte, et rejouer l'appel plus tard. Quand l'identifiant de connexion n'est
pas le compte, l'appeler aussi avec lui : les versions des réglages et des consignes, les tâches arrêtées depuis les
pages de suivi et, sans `McpCallAccount`, les appels au serveur MCP le portent.

Restent à l'application : ce qu'elle range elle-même (ses images, ses propres rangements à la place de
ceux du paquet, sauf les fils, les morceaux de mémoire et les serveurs ajoutés, effacés par leur
contrat), les jetons de ses connecteurs, dans les tables de `league/oauth2-server-bundle`, et les clés
de rafales (`Bursts`) où elle aurait écrit un compte.

## L'assistant pour une application de téléphone

Une application qui dessine elle-même ses écrans parle à l'assistant en JSON :

```yaml
# config/routes/synapse.yaml — derrière le pare-feu qui reconnaît les téléphones
synapse_api:
    resource: '@SynapseBundle/config/routes/api.php'
    prefix: /api/assistant
```

Chaque requête porte l'en-tête `Synapse-Contract` avec la révision qu'elle parle (1 aujourd'hui) ;
sans lui, elle reçoit un 400 ; en dessous du minimum, un 426, et l'application se met à jour. Cet
en-tête garde aussi une page d'un autre site d'écrire ici.

| Échange | Requête | Réponse |
|---|---|---|
| Ce que l'assistant offre | `GET /reglages?subject=` | allures, voix (`voice`) et si l'API la fait parler (`speak`), pistes, fichiers admis et leur poids (`files`), écrire pendant une réponse (`whileAnswering`), si les fils se cherchent par leurs mots (`searchable`), fichiers citables |
| Les fils | `GET /fils?subject=&q=&page=&trash=`, ou `all=1` pour ceux de tous les sujets permis | `conversations` (chacun avec son `subject`, `trashed` et `trashedAt`, la date ou nul), `more` ; `422` pour des mots (`q`) quand les conversations sont chiffrées |
| Le fil principal | `GET /fils/principal?last=` | comme un fil, ouvert au premier appel |
| Un fil | `GET /fils/<id>?last=` | ses `messages` (identifiant, texte en Markdown, fichiers avec leur type et ce qui en a été lu, ceux qu'un programme a faits compris, outils appelés dans `trace` — `label`, `state`, pour un calcul en Python `code` et `result`, pour une page web lue `page` : `steps`, `url`, `title` et `image`, faite comme un fichier —, choix, phrase dite et adresse de sa voix, `dictated` pour un message dicté, `data` pour ce que l'application y a joint), `earlier` (vrai s'il y en a d'autres avant), ce qui attend l'accord |
| Parler | `POST /fils` — `{subject, conversation, id, message, references, pace, spoken}`, ou un formulaire avec `files[]` et `read[]` (le texte déjà lu du fichier à la même place) | un flux en lignes JSON |
| Trancher les gestes | `POST /fils/<id>/decisions` — `{decisions: {<geste>: true}}` | un flux |
| Refaire la réponse | `POST /fils/<id>/reprise` | un flux |
| Arrêter | `POST /fils/<id>/arret` | `202`, ou `204` si rien ne se faisait |
| Renommer, jeter, reprendre | `POST /fils/<id>/nom` — `{title}`, `POST /fils/<id>/corbeille`, `POST /fils/<id>/retour` | le fil |
| Effacer un fil pour de bon | `DELETE /fils/<id>` | `204`, ou `409` s'il n'est pas à la corbeille |
| Effacer un message | `POST /fils/<id>/messages/<m>/oubli` | `204`, ou `409` pendant une réponse |
| Un fichier joint | `GET /fils/<id>/messages/<m>/fichiers/<n>` | le fichier |
| La voix d'une réponse | `GET /fils/<id>/messages/<m>/voix` | le son gardé, ou fait et gardé la première fois (`404` si l'API ne fait pas parler la voix) |
| Faire dire une phrase | `POST /voix` — `{text}` | `audio/wav` |

Le flux (`application/x-ndjson`) porte une ligne par événement : `step`, `text` (un morceau à ajouter,
ou, avec `"fresh": true`, un texte qui remplace tout ce qui a été reçu), puis `done`
(`answer`, `spoken`, `conversation`, `title`, `message` — la dernière réponse gardée —, `pending`) ou `error` (`message`, une phrase à
montrer telle quelle). Pendant un long silence du modèle, une ligne `{"type":"ping"}` part toutes
les dix secondes. Un refus est un objet `{message}` en français.

Pendant une lecture, l'événement `step` arrive plusieurs fois pour le même outil, et son `label` peut
porter des mots de la page : l'afficher en texte, jamais en HTML.

`last`, un entier de 1 à 500, ne demande que les derniers messages montrés du fil (un geste accepté
ou refusé en est un), dans l'ordre ; toute autre valeur reçoit un `422`. Une application qui relit le
fil pendant une réponse le donne : seule la fin du fil se lit alors en base, et chaque message garde
ses outils, ses choix et ses images. Sans lui, tout le fil vient et `earlier` est faux.

Le téléphone peut joindre des sons en plus des images et des PDF (un vocal), et choisir lui-même
l'identifiant du fil (`conversation`) et du message (`id`), des UUID : un fil inconnu sous un UUID
s'ouvre, et un message renvoyé ne se double pas. Un fil d'un autre compte reste introuvable, comme
un fil dont `ChatSetup::allows()` refuse le sujet. Un message envoyé dans un fil sans redire son
sujet y va ; un autre sujet que le sien ne le trouve pas.

`synapse.chat.api.speak: false` ferme `POST /voix` et garde l'API d'appeler le fournisseur de voix :
elle ne sert plus que les sons déjà gardés, et n'annonce que ceux-là.

Un service de l'application qui implémente `ShownData` choisit ce que l'API montre de `data`
(`shown($fil, $message, $donnees)`) ; sans lui, les données sortent telles quelles.

## Les pages de suivi

Le paquet livre aussi les pages de suivi de l'IA, sur le design system, en sept onglets et deux
groupes. Chaque information n'y a qu'une place.

**Suivi**, ce que l'IA a fait et ce que cela coûte :

- **l'aperçu** : ce qui demande d'agir — ce que les réglages ont de faux, les modèles mis de côté,
  les tâches dont un appel sur cinq n'a pas abouti —, la dépense du jour face à sa limite, les appels
  du jour et ceux qui n'ont pas abouti, la dépense sur sept jours, et ce que l'assistant n'a pas pu
  faire ;
- **les tâches** : une ligne par tâche, qui s'ouvre sur sa fiche — ce qui la lance et son prochain
  passage, ses tours, son modèle (son nom et sa version chez le fournisseur, avec le nom des réglages
  quand il diffère ; chaque étage, pour une tâche qui en a), son effort de réflexion, la zone de ses
  données, ce qu'elle a fait et coûté sur 24 heures, 3 jours ou 7 jours, ce qu'elle lit, écrit et
  enchaîne, et ses outils. Les tâches que l'application déclare viennent d'abord, puis ses usages
  qu'aucune ne déclare ; ensuite, ce que l'assistant a programmé, qu'un bouton arrête (voir « Les
  tâches »). La même durée se lit en **carte** : ce qui lance chaque tâche, dessiné d'après les
  déclarations et d'après le journal, avec les passages, les appels et la dépense de chaque lien, et
  les écarts entre le code et ce qui a servi (voir « La carte ») ;
- **les dépenses** : sur 24 heures, 7, 30 ou 90 jours, un mois ou deux dates (366 jours au plus),
  filtrées par modèle, par tâche ou par personne ; la dépense, le coût moyen d'un appel (avec la part
  des tokens envoyés que le cache du fournisseur a resservie, à prix réduit), son rythme
  sur un mois (ou, sur une longue période, le jour le plus cher), un graphique heure par heure ou
  jour par jour avec la ligne de la limite, puis la part de chaque modèle, de chaque partie de
  l'application, de chaque tâche et des personnes qui dépensent le plus — une répartition d'une seule
  ligne se dit en une phrase — et les raisons des appels qui n'ont pas abouti. Deux dates illisibles ou à
  l'envers ne passent pas en silence : la page dit quelle période elle montre à la place ;
- **les appels** : le journal, filtré par tâche, par modèle, par résultat, par personne ou par jour —
  les appels d'empreintes compris, chacun avec ses tokens envoyés et son coût ; un
  appel qui n'a pas abouti dit pourquoi en clair, avec le code que le journal garde ; un appel qui sert
  un étage de sa tâche le dit à côté d'elle ; chaque appel montre
  ce qu'il a consommé et coûté, les autres appels de la même réponse, et sa trace quand elle existe.
  Il se lit aussi réponse par réponse, et une troisième vue liste les outils échangés avec les
  services reliés, dès qu'il y en a.

**Réglages**, ce qui se change :

- **les modèles** : les modèles qui échouent et ceux mis de côté, avec « Réessayer
  maintenant », puis qui fait quoi. Chaque niveau de texte (rapide, courant, puissant, puis ceux de
  l'application), l'image, la voix et les empreintes tiennent chacun sur une ligne, qui dit les tâches
  qui le suivent, le modèle, ses secours (et ce qu'ils savent de moins) et l'effort de réflexion (qu'un
  modèle d'empreintes n'a pas) ; « Modifier » ouvre ses choix, les deux premiers secours compris.
  Sous « Les exceptions », seulement les tâches et les étages réglés autrement que leur niveau, ou à
  qui l'application donne leur propre réflexion : chacun dit le niveau prévu et se rend à lui d'un
  geste ; « Régler une tâche à part » ouvre une tâche qui suit encore le sien. Une tâche de texte ou un
  étage peut prendre un niveau de l'application. Une tâche qui a des besoins les montre en icônes et en
  mots, et ses choix ne laissent prendre qu'un modèle qui sait les remplir. Une tâche ne se voit
  proposer que des
  modèles de sa sorte : une tâche de voix des modèles de voix, une tâche qui nomme un modèle
  d'empreintes des modèles d'empreintes, et un niveau de texte jamais ni l'un ni l'autre ; le
  niveau « empreintes » et ses tâches ne proposent que les modèles d'empreintes du catalogue, pas
  même un modèle qu'il ne connaît pas ; un
  modèle déjà choisi reste toujours dans sa liste, pour qu'enregistrer la page ne l'efface jamais.
  Une seconde vue est **le catalogue** : la liste de tous les modèles des fournisseurs branchés,
  qu'ils soient activés ou
  non, avec leur type (texte, image, voix, empreintes), ce qu'ils savent faire en icônes, leur fenêtre de
  lecture quand on la connaît et leur prix (publics, plein tarif, dans la monnaie du fournisseur). On la filtre (nom, fournisseur,
  type, état, et des pastilles cliquables par compétence) et on la trie par colonne (nom, fournisseur,
  type, fenêtre de lecture, prix, état) ; un interrupteur active ou désactive chaque modèle, et
  refuse de retirer un modèle que les réglages choisissent encore. L'essai des modèles utilisés s'y
  lance ; il se paie, et demande donc confirmation ;
- **les outils et les options**, en trois parties. « Options » : chacune désactivée, toujours activée
  ou au choix de chaque personne, rangées par sujet. « Protections » : celles qui sont coupées d'abord,
  avec ce que l'on risque, puis celles qui sont actives (voir « Les protections qui se coupent »).
  « Outils » : une ligne par outil de l'assistant, avec son effet et son réglage, sous les groupes que
  l'application nomme (`tool_groups`) ; ceux qu'une option commande et ceux du seul serveur MCP sont à
  part, repliés. « Détail » le montre tel que le modèle le lit — sa description, ses paramètres,
  l'autorisation qu'il demande, l'effet qu'il déclare — et dit où il est proposé ; ceux qui risquent
  d'égarer le modèle passent en tête de leur groupe (description maigre, paramètre sans description,
  outil qui peut détruire sans droit qui le garde) ;
- **les limites** : les limites de dépense (par jour, par réponse) et les limites d'utilisation
  (demandes par personne et par heure, appels d'un outil externe par minute).

Le document entier des réglages, en JSON, reste là pour un modèle absent de la liste, avec les
versions, où l'on revient à une version passée. L'un et l'autre s'ouvrent depuis chaque onglet de
réglages, et y ramènent.

Les montants se lisent partout de la même façon : deux décimales à partir d'une unité, et sous
l'unité assez de décimales pour garder deux chiffres parlants — « 0,25 USD », « 0,0021 USD ».

Rien ne s'enregistre qui laisserait un appel sans modèle, sans prix ou sans taux : les fautes sont
nommées et rien ne change. Chaque enregistrement crée une version qui dit qui l'a faite — le compte
connecté, ou « écran » sans compte — et sert dès l'appel suivant.

**Les parties de l'application.** Un usage écrit `partie.type` — `learning.atelier`,
`assistant.chat` — se lit « learning · atelier » à l'écran, et les dépenses se comptent alors aussi
par partie (`learning`). Rien d'autre à déclarer : la rubrique paraît dès qu'un appel de la période
porte un point.

**Les traces.** Le journal ne garde que des identifiants. La consigne, les messages, les outils
proposés, la réponse et l'échange brut avec la plateforme vont dans une table à part,
`synapse_call_trace`, que la page d'un appel montre en onglets. Les secrets y sont masqués, les
fichiers joints réduits à leur taille, et les en-têtes HTTP — où sont les clés — jamais relevés.
Elles s'écrivent en développement (`kernel.debug`), et restent coupées en production tant que
l'application ne les allume pas ; elles s'effacent d'elles-mêmes après `keep_days` jours.

```yaml
synapse:
    traces:
        enabled: true                         # nul par défaut : suit kernel.debug
        keep_days: 7
        http_clients: ['http_client.anthropic'] # les clients HTTP dont l'échange brut est relevé
```

Vertex AI, servi par le paquet, voit son échange brut relevé sans rien déclarer. Une autre
plateforme le voit si son client HTTP est nommé dans `http_clients` ; sinon, la trace garde tout
sauf l'onglet « Échange brut ».

Elles demandent `symfony/twig-bundle` et `symfony/security-csrf`, et s'ouvrent au droit
`ROLE_ADMIN` par défaut :

```yaml
# config/packages/synapse.yaml
synapse:
    admin:
        layout: base.html.twig   # le gabarit que les pages étendent
        role: ROLE_ADMIN         # nul : l'application garde elle-même l'adresse

# config/routes/synapse.yaml
synapse_admin:
    resource: '@SynapseBundle/config/routes/admin.php'
    prefix: /ia
```

Le gabarit de l'application doit avoir les blocs `title`, `stylesheets` et `body` : les pages y
posent leur titre, leur petite feuille de style et leur contenu. `synapse:doctor` échoue quand
`synapse.admin.layout` nomme un gabarit absent. Un `synapse.chat.layout` absent est seulement
signalé, la fenêtre posée dans une page de l'application s'en passant, sauf si les connecteurs sont
branchés : leur page d'accord l'étend, et le doctor échoue alors.

**Les feuilles du design system.** Les pages de suivi et la fenêtre de discussion se servent de
trois feuilles, dans cet ordre : `tokens.css` (couleurs, tailles, espaces), `base.css`
(`app-stack`, `app-row`, `app-muted`, `app-tabular-nums`, `app-sr-only`…) et `components.css`
(cartes, tableaux, boutons, encadrés, discussion). `@DesignSystem/layout.html.twig` les charge ; un
gabarit qui ne l'étend pas les charge lui-même :

```twig
{% block stylesheets %}
    <link rel="stylesheet" href="{{ asset('bundles/designsystem/tokens.css') }}">
    <link rel="stylesheet" href="{{ asset('bundles/designsystem/base.css') }}">
    <link rel="stylesheet" href="{{ asset('bundles/designsystem/components.css') }}">
{% endblock %}
```

Sans `base.css`, les blocs se touchent et les textes réservés aux lecteurs d'écran s'affichent. Elle
met aussi en forme la page entière (titres, textes, liens) : l'essayer sur une page de l'application
avant de la charger partout.

**Les outils réservés au serveur MCP.** Une application qui sert à son serveur MCP une boîte
d'outils à part la montre dans l'onglet « Outils et options » en l'étiquetant ; ses outils y sont marqués
« réservé aux services reliés », et rien n'est offert de plus à l'assistant. Un outil que
l'assistant a déjà sous le même nom n'y paraît qu'une fois.

```yaml
services:
    app.connector.toolbox:
        class: Symfony\AI\Agent\Toolbox\Toolbox
        tags: ['synapse.mcp_toolbox']
```

**Les onglets de l'application.** Une application ajoute ses propres pages au suivi, en onglets
placés après ceux du paquet, chacun nommé et menant à une de ses routes, sans paramètres :

```yaml
synapse:
    admin:
        tabs:
            - { label: Consignes, route: app_prompts }
```

Sa page se pose dans le même cadre en étendant `@Synapse/admin/_frame.html.twig` et en remplissant
le bloc `synapse_admin` (`synapse_heading` et `synapse_intro` sont là aussi) ; elle prend le gabarit
de `synapse.admin.layout` sans rien passer. Son onglet est marqué comme courant dès que la route de
la page est la sienne ; une page qui répond sous une autre route le dit en passant `synapse_tab`
avec la route de l'onglet. La page reste à garder par l'application : l'onglet n'ouvre aucun droit.

```twig
{% extends '@Synapse/admin/_frame.html.twig' %}

{% block synapse_admin %}…{% endblock %}
```

**L'essai des modèles.** Le bouton qui essaie chaque modèle des réglages passe par `ModelProbe`, la porte
par défaut. Une application dont le site n'a pas les clés des fournisseurs déclare le sien sous ce nom,
qui demande l'essai au programme qui les a ; ce qu'il rend s'affiche tel quel.

```yaml
services:
    ArnaudMoncondhuy\Synapse\ModelProbe:
        class: App\Service\FarModelProbe
```

## Les commandes

| Commande | Ce qu'elle fait |
|---|---|
| `synapse:settings:import <fichier>` | Enregistre une nouvelle version des réglages (`--author`, `--note`) ; avec `--if-empty`, seulement s'il n'y en a encore aucun, pour qu'un déploiement donne les premiers réglages sans jamais écraser les suivants ; avec `--add-missing`, n'ajoute que ce qui manque à la version en cours (voir « La déclaration de l'application »). Imprime ce qui a été pris au catalogue, les protections que le fichier coupe, et les avertissements des réglages enregistrés. |
| `synapse:declaration:check [fichier]` | Juge la déclaration de l'application (par défaut celle de `synapse.declaration`) contre son code, et sort en erreur sur la moindre faute. |
| `synapse:settings:export` | Écrit en JSON les réglages en vigueur ; `--id` pour une version passée, `--history` pour la liste. |
| `synapse:guides:skill` | Compose une compétence claude.ai (zip) depuis les fiches de méthode ; présente quand `read_guide` est offert. |
| `synapse:doctor` | Dit ce qui manque au branchement (une table, un paquet, une ligne de configuration, une clé que l'application donne) sans rien réparer, vérifie que les réglages en vigueur suffisent au code d'aujourd'hui, fait tourner un programme dans le bac à sable et demande au navigateur s'il est prêt quand l'application s'en sert, et annonce les modèles bientôt retirés ; `--live` essaie chaque modèle pour de vrai, par une question d'un mot qui se paie. |
| `synapse:report` | Montre, par jour, usage et modèle, les appels, les échecs et leur raison, le temps habituel et le plus long, et la dépense face au plafond du jour (`--days`, 7 par défaut). |
| `synapse:bench <fichier.yaml>` | Joue un banc d'essai contre la vraie IA (voir plus bas) ; `--modele` (plusieurs fois) pour comparer des modèles, `--cas` pour ne jouer que certains cas, `--rapport` pour écrire le rapport en Markdown. Joue aussi les appels à format fixe de l'application (`TrialCall`). Présente quand `symfony/yaml` est installé. |
| `synapse:tasks:run` | Fait passer ce qui est dû : ce que l'assistant a programmé, et les tâches déclarées dont l'application donne l'exécutant ; à lancer chaque minute. Un autre passage en cours l'arrête aussitôt. |
| `synapse:wake` | Fait passer les réveils dont c'est l'heure, simples et à deux étages, puis sonner les mots gardés dont l'heure est venue (`--reveil` pour un seul, `--force` sans attendre son heure, ni la journée, ni l'écart, ni du neuf) ; à lancer chaque minute, ou à intervalle régulier, par le planificateur du serveur. |
| `synapse:memories:to-facts` | Reprend les notes de l'ancienne table `synapse_memory` dans `synapse_fact`, sous leurs identifiants ; relancée, elle ne refait rien, et l'ancienne table reste. |
| `synapse:conversations:reindex` | Range à part le texte et les données des messages gardés avant la 0.20, pour que la recherche dans les fils les trouve (`--batch`, 500 par défaut) ; relancée, elle ne refait rien. Présente quand les fils vivent dans la base du paquet. |
| `synapse:conversations:encrypt` | Chiffre les fils et les réponses gardées écrits avant `synapse.conversation_cipher`, pièces jointes comprises ; relancée, elle ne reprend que ce qui reste. Présente quand un chiffreur est nommé. |

Revenir en arrière, c'est exporter une version passée et l'importer de nouveau, ou la reprendre
depuis la page des versions : l'historique garde les deux.

### Le banc d'essai

Un banc d'essai est un fichier YAML : une liste de cas, chacun avec ce que la réponse doit dire,
ne pas dire, et les outils qu'elle doit appeler ou laisser.

```yaml
- nom: Le dossier en cours
  usage: chat
  consigne: Tu aides une personne à suivre ses dossiers.
  sujet: dossier:14
  message: Où en est le dossier 14 ?
  attendu:
    dit: [relance]
    ne_dit_pas: [je ne sais pas]
    outils: [look_up_record]
    outils_sans: [close_record]
    reponse: Il attend la relance du client.
```

Chaque cas est joué en répétition : un outil qui ne se déclare pas en lecture seule n'est pas
exécuté, il reste en attente et se compte comme appelé. Rien de ce que le banc joue ne touche
donc aux données. Un modèle nommé par `--modele` est le seul essayé, sans repli, et seulement
s'il est servi dans la zone de l'usage. `reponse` demande un juge : l'usage que nomme
`bench.judge_purpose` lit la réponse contre l'attendu. Chaque passage s'écrit au journal des
appels ; le coût total s'affiche à la fin.

Un cas peut aussi essayer un **appel à format fixe** de l'application, celui qui rend des champs
(une note lue, un mail trié) plutôt qu'une réponse. L'application le déclare en implémentant
`TrialCall` (`name()`, et `call($entree, $contexte)` qui rend les champs ou rien) ; le service est
pris tout seul. Le cas nomme l'appel et ce qu'il reçoit, et juge chaque champ, sans IA :

```yaml
- nom: Une note datée
  appel: read_note
  entree: {text: "Rappeler le garage, le 2026-12-24"}
  attendu:
    champs:
      title: {contient: [garage], sans: [rappeler]}
      due: {au_plus: 2026-12-31, vide: false}
      kind: appel      # égal à
      place: ~         # vide
```

Un cas peut écrire l'appel lui-même à la place : `usage`, `consigne`, `message` et `format` (le
schéma JSON de la réponse). Le contexte qu'il reçoit est en répétition, avec le modèle que nomme
`--modele`.

**Un essai que les plafonds n'arrêtent pas.** Une application qui joue ses propres essais décore ses
réglages par `Testing\TrialSettings`, que le paquet ne déclare jamais lui-même :

```yaml
# config/services.yaml
when@dev:
    services:
        ArnaudMoncondhuy\Synapse\Testing\TrialSettings:
            decorates: ArnaudMoncondhuy\Synapse\SettingsStore
            arguments: ['@.inner', '%kernel.environment%']
```

```php
$results = $this->trialSettings->withoutCeilings(fn (): array => $this->playTheCases());
```

Le temps de cette fonction, et dans ce seul processus, la porte ne voit plus ni plafond du jour, du
mois, d'un usage ou d'une personne, ni réserve, ni frein d'une heure. Le reste ne change pas :
modèles, réflexion, prix, plafond d'une réponse (`ceilings.answer`), gestes comptés. Chaque appel
s'écrit au journal avec son coût, qui compte donc dans les plafonds une fois l'essai fini. Aucun
réglage ne s'enregistre pendant l'essai, et hors des environnements `dev` et `test` les plafonds restent.
`synapse:bench`, lui, garde les plafonds.

## Les règles

Chaque règle de comportement, et le test qui la tient, est dans [docs/decisions.md](docs/decisions.md).

## Vérifier

```bash
./check.sh
```

La routine fait aussi tourner les tests du JavaScript de la fenêtre de discussion
(`node --test tests/js/*.test.mjs`), sans dépendance à installer : Node suffit.

Elle ne lance pas les essais du bac à sable, qui demandent Docker. Avant une version qui touche
`sandbox/`, les lancer, avec la preuve que chaque protection retirée se voit :

```bash
python3 sandbox/tests/check.py
python3 sandbox/tests/check.py --prove
```
