<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

use ArnaudMoncondhuy\Synapse\Agent\Assistant;
use ArnaudMoncondhuy\Synapse\Agent\Authorship;
use ArnaudMoncondhuy\Synapse\Agent\BrowserToolbox;
use ArnaudMoncondhuy\Synapse\Agent\CodeSandbox;
use ArnaudMoncondhuy\Synapse\Agent\CodeSandboxToolbox;
use ArnaudMoncondhuy\Synapse\Agent\GatewayPlatform;
use ArnaudMoncondhuy\Synapse\Agent\HelpersToolbox;
use ArnaudMoncondhuy\Synapse\Agent\PageReader;
use ArnaudMoncondhuy\Synapse\Agent\QuestionQueue;
use ArnaudMoncondhuy\Synapse\Agent\RunScope;
use ArnaudMoncondhuy\Synapse\Agent\SearchWordingToolbox;
use ArnaudMoncondhuy\Synapse\Agent\Speaker;
use ArnaudMoncondhuy\Synapse\Agent\ToolConsents;
use ArnaudMoncondhuy\Synapse\Agent\Transcriber;
use ArnaudMoncondhuy\Synapse\Agent\Trial\Bench;
use ArnaudMoncondhuy\Synapse\Agent\Trial\FormattedBench;
use ArnaudMoncondhuy\Synapse\Agent\Trial\Judge;
use ArnaudMoncondhuy\Synapse\Agent\Wake\TwoStageWaker;
use ArnaudMoncondhuy\Synapse\Agent\Wake\Waker;
use ArnaudMoncondhuy\Synapse\Agent\WebBrowser;
use ArnaudMoncondhuy\Synapse\Agent\WebResearch;
use ArnaudMoncondhuy\Synapse\Bridge\Anthropic\KeepInstructions;
use ArnaudMoncondhuy\Synapse\Bridge\Anthropic\OpenClaudeCatalogPass;
use ArnaudMoncondhuy\Synapse\Bridge\Console\BenchCommand;
use ArnaudMoncondhuy\Synapse\Bridge\Console\CheckDeclarationCommand;
use ArnaudMoncondhuy\Synapse\Bridge\Console\DoctorCommand;
use ArnaudMoncondhuy\Synapse\Bridge\Console\EncryptConversationsCommand;
use ArnaudMoncondhuy\Synapse\Bridge\Console\ExportSettingsCommand;
use ArnaudMoncondhuy\Synapse\Bridge\Console\GuideSkillCommand;
use ArnaudMoncondhuy\Synapse\Bridge\Console\ImportSettingsCommand;
use ArnaudMoncondhuy\Synapse\Bridge\Console\MemoriesToFactsCommand;
use ArnaudMoncondhuy\Synapse\Bridge\Console\OriginOfCommands;
use ArnaudMoncondhuy\Synapse\Bridge\Console\PurgeTracesCommand;
use ArnaudMoncondhuy\Synapse\Bridge\Console\ReindexConversationsCommand;
use ArnaudMoncondhuy\Synapse\Bridge\Console\ReportCommand;
use ArnaudMoncondhuy\Synapse\Bridge\Console\RunTasksCommand;
use ArnaudMoncondhuy\Synapse\Bridge\Console\WakeCommand;
use ArnaudMoncondhuy\Synapse\Bridge\Console\Wiring;
use ArnaudMoncondhuy\Synapse\Bridge\Doctrine\AccountEraser;
use ArnaudMoncondhuy\Synapse\Bridge\Doctrine\ConversationVault;
use ArnaudMoncondhuy\Synapse\Bridge\Doctrine\DoctrineAddedServers;
use ArnaudMoncondhuy\Synapse\Bridge\Doctrine\DoctrineBursts;
use ArnaudMoncondhuy\Synapse\Bridge\Doctrine\DoctrineCallLog;
use ArnaudMoncondhuy\Synapse\Bridge\Doctrine\DoctrineCallTraces;
use ArnaudMoncondhuy\Synapse\Bridge\Doctrine\DoctrineConversations;
use ArnaudMoncondhuy\Synapse\Bridge\Doctrine\DoctrineFacts;
use ArnaudMoncondhuy\Synapse\Bridge\Doctrine\DoctrineFeatureChoices;
use ArnaudMoncondhuy\Synapse\Bridge\Doctrine\DoctrineGestures;
use ArnaudMoncondhuy\Synapse\Bridge\Doctrine\DoctrineHeldAnswerStore;
use ArnaudMoncondhuy\Synapse\Bridge\Doctrine\DoctrineInitiatives;
use ArnaudMoncondhuy\Synapse\Bridge\Doctrine\DoctrineKeptWords;
use ArnaudMoncondhuy\Synapse\Bridge\Doctrine\DoctrineMcpAgents;
use ArnaudMoncondhuy\Synapse\Bridge\Doctrine\DoctrineMcpCalls;
use ArnaudMoncondhuy\Synapse\Bridge\Doctrine\DoctrineMissingReports;
use ArnaudMoncondhuy\Synapse\Bridge\Doctrine\DoctrineModelRests;
use ArnaudMoncondhuy\Synapse\Bridge\Doctrine\DoctrinePromptStore;
use ArnaudMoncondhuy\Synapse\Bridge\Doctrine\DoctrineQuestions;
use ArnaudMoncondhuy\Synapse\Bridge\Doctrine\DoctrineScheduledTasks;
use ArnaudMoncondhuy\Synapse\Bridge\Doctrine\DoctrineSettingsStore;
use ArnaudMoncondhuy\Synapse\Bridge\Doctrine\DoctrineTaskPasses;
use ArnaudMoncondhuy\Synapse\Bridge\Doctrine\DoctrineToolChoices;
use ArnaudMoncondhuy\Synapse\Bridge\Doctrine\PostgresMemoryChunks;
use ArnaudMoncondhuy\Synapse\Bridge\Google\GoogleTokenHttpClient;
use ArnaudMoncondhuy\Synapse\Bridge\Google\KeyedVertexPlatforms;
use ArnaudMoncondhuy\Synapse\Bridge\Google\VertexPlatforms;
use ArnaudMoncondhuy\Synapse\Bridge\Http\Pulse;
use ArnaudMoncondhuy\Synapse\Bridge\Http\TracingHttpClient;
use ArnaudMoncondhuy\Synapse\Bridge\Mcp\AgentWatch;
use ArnaudMoncondhuy\Synapse\Bridge\Mcp\Client\AddedServerKeys;
use ArnaudMoncondhuy\Synapse\Bridge\Mcp\Client\AddressGuard;
use ArnaudMoncondhuy\Synapse\Bridge\Mcp\Client\GuardedHttpClient;
use ArnaudMoncondhuy\Synapse\Bridge\Mcp\Client\McpHttpClient;
use ArnaudMoncondhuy\Synapse\Bridge\Mcp\Client\OauthClient;
use ArnaudMoncondhuy\Synapse\Bridge\Mcp\Client\RemoteMcpToolbox;
use ArnaudMoncondhuy\Synapse\Bridge\Mcp\Client\RemoteServer;
use ArnaudMoncondhuy\Synapse\Bridge\Mcp\RemoteTools;
use ArnaudMoncondhuy\Synapse\Bridge\Mcp\ServerConnections;
use ArnaudMoncondhuy\Synapse\Bridge\Mcp\ServerInstructions;
use ArnaudMoncondhuy\Synapse\Bridge\Mcp\TokenCallAgent;
use ArnaudMoncondhuy\Synapse\Bridge\Mcp\ToolboxMcpLoader;
use ArnaudMoncondhuy\Synapse\Bridge\Messenger\AnswerInBackgroundHandler;
use ArnaudMoncondhuy\Synapse\Bridge\Messenger\BurstDispatcher;
use ArnaudMoncondhuy\Synapse\Bridge\Messenger\BurstMiddleware;
use ArnaudMoncondhuy\Synapse\Bridge\Messenger\MessengerAnswerQueue;
use ArnaudMoncondhuy\Synapse\Bridge\Messenger\OriginMiddleware;
use ArnaudMoncondhuy\Synapse\Bridge\Oauth\ConnectorCallbacks;
use ArnaudMoncondhuy\Synapse\Bridge\Oauth\ConsentListener;
use ArnaudMoncondhuy\Synapse\Bridge\Oauth\MetadataController;
use ArnaudMoncondhuy\Synapse\Bridge\Oauth\RegistrationController;
use ArnaudMoncondhuy\Synapse\Bridge\Oauth\TokenAuthenticator;
use ArnaudMoncondhuy\Synapse\Bridge\Ovh\KeyedOvhPlatform;
use ArnaudMoncondhuy\Synapse\Bridge\Ovh\OvhPlatform;
use ArnaudMoncondhuy\Synapse\Bridge\Poppler\PopplerFileText;
use ArnaudMoncondhuy\Synapse\Bridge\Routing\RouterLinkCheck;
use ArnaudMoncondhuy\Synapse\Bridge\Security\PermissionToolAccess;
use ArnaudMoncondhuy\Synapse\Bridge\Security\SodiumSeal;
use ArnaudMoncondhuy\Synapse\Bridge\Web\AdminController;
use ArnaudMoncondhuy\Synapse\Bridge\Web\AdminExtension;
use ArnaudMoncondhuy\Synapse\Bridge\Web\AdminScreen;
use ArnaudMoncondhuy\Synapse\Bridge\Web\ApiController;
use ArnaudMoncondhuy\Synapse\Bridge\Web\ChatController;
use ArnaudMoncondhuy\Synapse\Bridge\Web\ChatExtension;
use ArnaudMoncondhuy\Synapse\Bridge\Web\ChatScreen;
use ArnaudMoncondhuy\Synapse\Bridge\Web\FeaturesController;
use ArnaudMoncondhuy\Synapse\Bridge\Web\InitiativesController;
use ArnaudMoncondhuy\Synapse\Bridge\Web\LimitCards;
use ArnaudMoncondhuy\Synapse\Bridge\Web\MapScreen;
use ArnaudMoncondhuy\Synapse\Bridge\Web\Markdown;
use ArnaudMoncondhuy\Synapse\Bridge\Web\MemoryController;
use ArnaudMoncondhuy\Synapse\Bridge\Web\OriginOfRequests;
use ArnaudMoncondhuy\Synapse\Bridge\Web\PromptScreen;
use ArnaudMoncondhuy\Synapse\Bridge\Web\TasksScreen;
use ArnaudMoncondhuy\Synapse\Bridge\Web\UsageController;
use ArnaudMoncondhuy\Synapse\Conversation\Chat;
use ArnaudMoncondhuy\Synapse\Conversation\ChatFiles;
use ArnaudMoncondhuy\Synapse\Conversation\ChatPreparation;
use ArnaudMoncondhuy\Synapse\Conversation\FileReading;
use ArnaudMoncondhuy\Synapse\Conversation\HeldAnswers;
use ArnaudMoncondhuy\Synapse\Conversation\Summarizer;
use ArnaudMoncondhuy\Synapse\Conversation\ThreadTitles;
use ArnaudMoncondhuy\Synapse\Conversation\Titler;
use ArnaudMoncondhuy\Synapse\DependencyInjection\ListTablesInUsePass;
use ArnaudMoncondhuy\Synapse\DependencyInjection\OfferWakesPass;
use ArnaudMoncondhuy\Synapse\DependencyInjection\RefuseDelegateWithoutHelpersPass;
use ArnaudMoncondhuy\Synapse\DependencyInjection\RefuseToolsWithoutBackendPass;
use ArnaudMoncondhuy\Synapse\DependencyInjection\RefuseToolsWithoutPermissionPass;
use ArnaudMoncondhuy\Synapse\DependencyInjection\RefuseUnknownPlatformPass;
use ArnaudMoncondhuy\Synapse\DependencyInjection\RefuseUnplacedToolsPass;
use ArnaudMoncondhuy\Synapse\DependencyInjection\UseApplicationClockPass;
use ArnaudMoncondhuy\Synapse\DependencyInjection\UseApplicationToolFactoryPass;
use ArnaudMoncondhuy\Synapse\Editing\KnownModels;
use ArnaudMoncondhuy\Synapse\Editing\PromptEditor;
use ArnaudMoncondhuy\Synapse\Editing\SettingsEditor;
use ArnaudMoncondhuy\Synapse\Editing\SettingsFaults;
use ArnaudMoncondhuy\Synapse\Gateway\CallSlots;
use ArnaudMoncondhuy\Synapse\Gateway\Ceilings;
use ArnaudMoncondhuy\Synapse\Gateway\FoundSources;
use ArnaudMoncondhuy\Synapse\Gateway\Gateway;
use ArnaudMoncondhuy\Synapse\Gateway\GestureQuota;
use ArnaudMoncondhuy\Synapse\Gateway\StopRequests;
use ArnaudMoncondhuy\Synapse\Gateway\StreamedSearches;
use ArnaudMoncondhuy\Synapse\Gateway\Tracer;
use ArnaudMoncondhuy\Synapse\Memory\FactChunks;
use ArnaudMoncondhuy\Synapse\Memory\FactRevision;
use ArnaudMoncondhuy\Synapse\Memory\FactSources;
use ArnaudMoncondhuy\Synapse\Memory\FactUpkeep;
use ArnaudMoncondhuy\Synapse\Memory\GatewayMemoryEmbeddings;
use ArnaudMoncondhuy\Synapse\Memory\MemoryIndex;
use ArnaudMoncondhuy\Synapse\Memory\MemorySearch;
use ArnaudMoncondhuy\Synapse\Memory\RevisionBounds;
use ArnaudMoncondhuy\Synapse\Schedule\DueTasks;
use ArnaudMoncondhuy\Synapse\Schedule\PlannedTasks;
use ArnaudMoncondhuy\Synapse\Schedule\PlannedWords;
use ArnaudMoncondhuy\Synapse\Schedule\TaskBook;
use ArnaudMoncondhuy\Synapse\Schedule\Timing;
use ArnaudMoncondhuy\Synapse\Schedule\Upcoming;
use ArnaudMoncondhuy\Synapse\Schedule\WorkStep;
use ArnaudMoncondhuy\Synapse\Tool\AskPersonTool;
use ArnaudMoncondhuy\Synapse\Tool\BrowseWebTool;
use ArnaudMoncondhuy\Synapse\Tool\DelegateTool;
use ArnaudMoncondhuy\Synapse\Tool\FindFreeSlotsTool;
use ArnaudMoncondhuy\Synapse\Tool\GenerateImageTool;
use ArnaudMoncondhuy\Synapse\Tool\GuideBook;
use ArnaudMoncondhuy\Synapse\Tool\LeaveQuestionTool;
use ArnaudMoncondhuy\Synapse\Tool\ReadAttachmentTool;
use ArnaudMoncondhuy\Synapse\Tool\ReadGuideTool;
use ArnaudMoncondhuy\Synapse\Tool\RememberTool;
use ArnaudMoncondhuy\Synapse\Tool\ReportMissingTool;
use ArnaudMoncondhuy\Synapse\Tool\RunCodeTool;
use ArnaudMoncondhuy\Synapse\Tool\ScheduleTaskTool;
use ArnaudMoncondhuy\Synapse\Tool\SearchMemoryTool;
use ArnaudMoncondhuy\Synapse\Tool\SearchWebTool;
use ArnaudMoncondhuy\Synapse\Tool\WorkingHours;
use League\Bundle\OAuth2ServerBundle\Event\AuthorizationRequestResolveEvent;
use League\Bundle\OAuth2ServerBundle\Manager\ClientManagerInterface;
use League\Bundle\OAuth2ServerBundle\OAuth2Events;
use League\CommonMark\MarkdownConverter;
use League\OAuth2\Server\ResourceServer;
use Mcp\Capability\Registry\Loader\LoaderInterface;
use Nyholm\Psr7\Factory\Psr17Factory;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;
use Symfony\AI\Agent\Toolbox\Toolbox;
use Symfony\AI\Agent\Toolbox\ToolFactory\ReflectionToolFactory;
use Symfony\AI\Platform\Event\InvocationEvent;
use Symfony\AI\Platform\Event\ResultEvent;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\Argument\ServiceLocatorArgument;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Loader\Configurator\ReferenceConfigurator;
use Symfony\Component\DependencyInjection\Loader\Configurator\ServicesConfigurator;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\CacheStorage;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Yaml\Yaml;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Twig\Environment;

use function Symfony\Component\DependencyInjection\Loader\Configurator\inline_service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service_closure;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service_locator;
use function Symfony\Component\DependencyInjection\Loader\Configurator\tagged_iterator;

/**
 * Le point de montage du paquet.
 *
 * Les fichiers ne disent que ce qui tient au code : les usages, les plateformes branchées, où
 * ranger le journal et les réglages. Les modèles, leurs prix, les rôles et les plafonds sont des
 * réglages, rangés en base et modifiés par {@see SettingsEditor}.
 */
final class SynapseBundle extends AbstractBundle
{
    public const string TOOL_TAG = 'synapse.tool';

    public const string WAKE_TAG = 'synapse.wake';

    public const string TWO_STAGE_WAKE_TAG = 'synapse.two_stage_wake';

    /** Le service de Vertex AI servi depuis la région de chaque modèle. */
    public const string VERTEX_PLATFORM = 'synapse.platform.vertexai';

    /** Le service d'OVH AI Endpoints. */
    public const string OVH_PLATFORM = KnownModels::OVH_PLATFORM;

    /** Les outils du paquet qu'une application peut proposer au modèle. */
    public const array COMMON_TOOLS = ['ask_person', 'report_missing', 'remember', 'read_guide', 'find_free_slots', 'generate_image', 'read_attachment', 'delegate', 'schedule_task', 'search_web', 'leave_question', 'search_memory', CodeSandbox::TOOL, WebBrowser::TOOL];

    public const string HELPER_TAG = 'synapse.helper';

    public const string TASK_LIST_TAG = 'synapse.task_list';

    public const string PROMPT_LIST_TAG = 'synapse.prompt_list';

    public const string TASK_RUNNER_TAG = 'synapse.task_runner';

    public const string TASK_SHOWCASE_TAG = 'synapse.task_showcase';

    public const string TASK_DELIVERY_TAG = 'synapse.task_delivery';

    public const string TRIAL_CALL_TAG = 'synapse.trial_call';

    public const string PLANNED_TAG = 'synapse.planned_source';

    /** À poser sur une boîte d'outils que l'application ne sert qu'à son serveur MCP. */
    public const string MCP_TOOLBOX_TAG = 'synapse.mcp_toolbox';

    protected string $extensionAlias = 'synapse';

    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()
            ->children()
                ->scalarNode('purposes')
                    ->info('L\'énumération des usages de l\'application, qui implémente ArnaudMoncondhuy\Synapse\Purpose.')
                    ->isRequired()
                    ->cannotBeEmpty()
                ->end()
                ->scalarNode('declaration')
                    ->info('Le fichier JSON où l\'application déclare à Synapse ses niveaux, le niveau de chaque usage et de chaque étage, ses limites et ses outils : synapse:declaration:check le juge contre le code, synapse:settings:import --add-missing l\'applique. Par exemple « %kernel.project_dir%/config/synapse/settings.json ». Aucun par défaut.')
                    ->defaultNull()
                ->end()
                ->arrayNode('platforms')
                    ->info('Les identifiants des services de plateforme Symfony AI que les réglages peuvent nommer, par exemple « ai.platform.anthropic ».')
                    ->scalarPrototype()->cannotBeEmpty()->end()
                ->end()
                ->arrayNode('platform_labels')
                    ->info('Le nom de fournisseur que les pages de suivi montrent pour une plateforme de l\'application, par son identifiant : « Abonnement » pour des modèles servis par un abonnement plutôt que par l\'API, par exemple. Une plateforme sans nom ici garde celui du fabricant de ses modèles.')
                    ->normalizeKeys(false)
                    ->useAttributeAsKey('id')
                    ->scalarPrototype()->cannotBeEmpty()->end()
                ->end()
                ->arrayNode('vertex')
                    ->info('Vertex AI servi par le paquet, depuis la région que les réglages de chaque modèle disent, par le compte de service de l\'application (GOOGLE_APPLICATION_CREDENTIALS, ou celui que donne « keys »). Les réglages le nomment « synapse.platform.vertexai ». Demande symfony/ai-vertex-ai-platform et google/auth.')
                    ->validate()
                        ->ifTrue(static fn (array $vertex): bool => !isset($vertex['project_id']) && !isset($vertex['keys']))
                        ->thenInvalid('synapse.vertex demande « project_id », sauf quand « keys » donne le compte de service, qui dit son projet.')
                    ->end()
                    ->children()
                        ->scalarNode('project_id')->info('Le projet Google Cloud qui paie les appels. Avec « keys », il est facultatif : à défaut, c\'est celui du compte de service.')->cannotBeEmpty()->end()
                        ->scalarNode('keys')->info('Le service de l\'application (ProviderKeys) qui donne, à chaque appel, le texte JSON du compte de service ; GOOGLE_APPLICATION_CREDENTIALS ne sert alors pas.')->cannotBeEmpty()->end()
                        ->scalarNode('http_client')->info('Le client HTTP sous le jeton du compte de service : un client de l\'application qui règle ses délais ou garde copie des échanges, par exemple.')->defaultValue('http_client')->cannotBeEmpty()->end()
                    ->end()
                ->end()
                ->arrayNode('ovh')
                    ->info('OVH AI Endpoints servi par le paquet : ses modèles se choisissent au catalogue, l\'empreinte « bge-m3 » comprise. Les réglages le nomment « synapse.platform.ovh ». Demande symfony/ai-generic-platform.')
                    ->validate()
                        ->ifTrue(static fn (array $ovh): bool => isset($ovh['api_key']) === isset($ovh['keys']))
                        ->thenInvalid('synapse.ovh demande une clé, et une seule façon de la donner : « api_key », ou « keys ».')
                    ->end()
                    ->children()
                        ->scalarNode('api_key')->info('La clé d\'accès à AI Endpoints, prise dans l\'environnement.')->cannotBeEmpty()->end()
                        ->scalarNode('keys')->info('Le service de l\'application (ProviderKeys) qui donne la clé à chaque appel, au lieu de « api_key ».')->cannotBeEmpty()->end()
                        ->scalarNode('http_client')->info('Le client HTTP qui appelle OVH : un client de l\'application qui règle ses délais ou garde copie des échanges, par exemple.')->defaultValue('http_client')->cannotBeEmpty()->end()
                    ->end()
                ->end()
                ->scalarNode('safeguards')
                    ->info('Les protections ajoutées à la fin de chaque consigne qui part. Un autre texte les remplace ; seuls les réglages les coupent (protections.safeguards).')
                    ->defaultValue(Safeguards::BLOCK)
                    ->cannotBeEmpty()
                ->end()
                ->arrayNode('protections')
                    ->info('Les protections de l\'application, par leur nom : elles se coupent dans les réglages, à côté de celles du paquet (Protection), et le service Protections dit si l\'une d\'elles est active. Actives par défaut.')
                    ->useAttributeAsKey('name')
                    ->normalizeKeys(false)
                    ->validate()
                        ->ifTrue(static fn (array $own): bool => array_any(array_keys($own), static fn (int|string $name): bool => 1 !== preg_match('/^[a-z][a-z0-9_]*$/D', (string) $name)))
                        ->thenInvalid('Le nom d\'une protection s\'écrit en minuscules, chiffres et tirets bas, et commence par une lettre : %s')
                    ->end()
                    ->validate()
                        ->ifTrue(static fn (array $own): bool => array_any(array_keys($own), static fn (int|string $name): bool => null !== Protection::tryFrom((string) $name)))
                        ->thenInvalid('Une protection de l\'application ne reprend pas le nom d\'une protection du paquet : %s')
                    ->end()
                    ->arrayPrototype()
                        ->children()
                            ->scalarNode('label')->info('Ce que lit l\'administrateur : « Recherche après un mail ».')->isRequired()->cannotBeEmpty()->end()
                            ->scalarNode('description')->info('Tout ce qu\'elle protège, et ce que l\'on risque à la couper : l\'écran le montre sous « En savoir plus ».')->isRequired()->cannotBeEmpty()->end()
                            ->scalarNode('guards')->info('Ce qu\'elle fait, active, en une phrase courte. Absent : la première phrase de la description.')->defaultNull()->end()
                            ->scalarNode('risk')->info('Ce que l\'on risque, coupée, en une phrase courte.')->defaultNull()->end()
                        ->end()
                    ->end()
                ->end()
                ->scalarNode('call_log')
                    ->info('Le service du journal. Par défaut, la table du paquet, par la connexion Doctrine par défaut.')
                    ->defaultValue('synapse.call_log.doctrine')
                ->end()
                ->scalarNode('settings_store')
                    ->info('Le service où se rangent les versions des réglages. Par défaut, la table du paquet.')
                    ->defaultValue('synapse.settings_store.doctrine')
                ->end()
                ->scalarNode('missing_reports')
                    ->info('Le service où se rangent les signalements de ce qui a manqué au modèle. Par défaut, la table du paquet.')
                    ->defaultValue('synapse.missing_reports.doctrine')
                ->end()
                ->scalarNode('model_rests')
                    ->info('Le service où la porte compte les échecs de suite de chaque modèle et note ceux qu\'elle met de côté. Par défaut, la table du paquet.')
                    ->defaultValue('synapse.model_rests.doctrine')
                ->end()
                ->scalarNode('gestures')
                    ->info('Le service où se comptent les gestes que les réglages bornent par personne (ceilings.gestures). Par défaut, la table du paquet.')
                    ->defaultValue('synapse.gestures.doctrine')
                ->end()
                ->arrayNode('gesture_names')
                    ->info('Le nom lisible des gestes comptés (ceilings.gestures), par leur nom : « facts_person_changes: Ce que je sais de toi, corrigé ». Il passe avant celui de l\'outil et celui du paquet.')
                    ->useAttributeAsKey('name')
                    ->normalizeKeys(false)
                    ->scalarPrototype()->cannotBeEmpty()->end()
                ->end()
                ->scalarNode('referenced_files')
                    ->info('Le service de l\'application qui laisse citer ses fichiers dans une discussion (ReferencedFiles) : le fichier reste chez elle, et elle le rouvre à chaque réponse. Aucun par défaut.')
                    ->defaultNull()
                ->end()
                ->scalarNode('memories')
                    ->info('Le service où se rangent les notes de l\'assistant, quand l\'outil remember est offert. Par défaut, les faits du paquet (synapse.facts.store).')
                    ->defaultValue('synapse.memories.facts')
                ->end()
                ->arrayNode('facts')
                    ->info('La mémoire à faits : ce que l\'assistant sait, chaque fait avec ses preuves, sa certitude et d\'où il vient.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('store')
                            ->info('Le service où se rangent les faits (Facts). Par défaut, la table du paquet.')
                            ->defaultValue('synapse.facts.doctrine')
                        ->end()
                        ->arrayNode('evidence_kinds')
                            ->info('Les sortes de preuves de l\'application, par leur nom (« note », « mail ») : leur rang (person : la personne l\'a dit ; life : sa vie le montre ; others : d\'autres l\'écrivent), si elles désignent une source, et leur nom à l\'écran. Le paquet déclare déjà said, accepted et web.')
                            ->useAttributeAsKey('name')
                            ->arrayPrototype()
                                ->children()
                                    ->enumNode('rank')->values(['person', 'life', 'others'])->isRequired()->end()
                                    ->booleanNode('source')->info('Vrai quand une preuve de cette sorte désigne sa source, que le résolveur revérifie.')->defaultFalse()->end()
                                    ->scalarNode('label')->defaultNull()->end()
                                ->end()
                            ->end()
                        ->end()
                        ->scalarNode('resolver')
                            ->info('Le service de l\'application qui revérifie une preuve à sa source et dit ce qui ne se confie plus (EvidenceResolver). Par défaut, le service déclaré sous le nom de l\'interface, s\'il existe ; sans lui, seules les preuves sans source et les adresses web se prennent.')
                            ->defaultNull()
                        ->end()
                        ->arrayNode('revision')
                            ->info('Les bornes d\'une révision des faits par le modèle (FactRevision).')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->integerNode('retained')->info('Le plus de faits neufs par révision.')->min(0)->defaultValue(5)->end()
                                ->integerNode('changes')->info('Le plus de faits revus ou fermés par révision.')->min(0)->defaultValue(5)->end()
                                ->integerNode('merged')->info('Le plus de faits fondus dans un autre par révision.')->min(0)->defaultValue(5)->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('memory')
                    ->info('La mémoire où l\'on cherche par les mots et par le sens (outil search_memory) : des morceaux de ce que l\'application garde, et les faits.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('chunks')
                            ->info('Le service où se rangent les morceaux (MemoryChunks). Par défaut, une table PostgreSQL avec pgvector, que l\'application crée par une migration (PostgresMemoryChunks::schema()).')
                            ->defaultValue('synapse.memory_chunks.postgres')
                        ->end()
                        ->scalarNode('table')
                            ->info('La table des morceaux dans PostgreSQL. Une application qui a déjà la sienne, aux mêmes colonnes, la nomme ici.')
                            ->defaultValue(PostgresMemoryChunks::TABLE)
                        ->end()
                        ->scalarNode('text_search')
                            ->info('La configuration de recherche plein texte de PostgreSQL qui remplit la colonne des mots : « simple », « french », « english », ou celle de l\'application (PostgresMemoryChunks::unaccented()).')
                            ->defaultValue('simple')
                        ->end()
                        ->integerNode('dimensions')
                            ->info('La longueur des empreintes de sens rangées.')
                            ->min(16)->max(16000)
                            ->defaultValue(3072)
                        ->end()
                        ->scalarNode('purpose')
                            ->info('La valeur de l\'usage qui calcule les empreintes de sens, dont le rôle est « embedding ». Nul : la mémoire se cherche par les mots seuls.')
                            ->defaultNull()
                        ->end()
                        ->scalarNode('embeddings')
                            ->info('Le service de l\'application qui calcule les empreintes de la mémoire (MemoryEmbeddings). Nul : la porte, sous l\'usage synapse.memory.purpose (synapse.memory_embeddings.gateway) ; sans usage non plus, par les mots seuls.')
                            ->defaultNull()
                        ->end()
                        ->floatNode('search_share')
                            ->info('La part des plafonds du jour de l\'usage des empreintes que le rangement laisse aux recherches, entre 0 et 1 : passé ce point, il reprend le lendemain, et les recherches gardent le sens.')
                            ->defaultValue(GatewayMemoryEmbeddings::SEARCH_SHARE)
                        ->end()
                        ->scalarNode('sources')
                            ->info('Le service de l\'application qui dit les sources de sa mémoire et les revérifie (MemorySources). Nul : les faits du paquet seuls.')
                            ->defaultNull()
                        ->end()
                        ->scalarNode('favoured')
                            ->info('Une sorte de source qui garde au moins une place sur trois dans les résultats, tant qu\'il en reste qui répondent. Nul : aucune.')
                            ->defaultNull()
                        ->end()
                        ->scalarNode('timezone')
                            ->info('Le fuseau des dates écrites dans les morceaux des faits et dans les résultats de search_memory.')
                            ->defaultValue('Europe/Paris')
                        ->end()
                    ->end()
                ->end()
                ->scalarNode('feature_choices')
                    ->info('Le service où se rangent les interrupteurs des personnes, pour les options laissées à leur choix. Par défaut, la table du paquet.')
                    ->defaultValue('synapse.feature_choices.doctrine')
                ->end()
                ->scalarNode('tool_choices')
                    ->info('Le service où se rangent les choix des personnes pour les outils de l\'assistant (interdit, sur demande, tout le temps). Par défaut, la table du paquet.')
                    ->defaultValue('synapse.tool_choices.doctrine')
                ->end()
                ->scalarNode('prompt_store')
                    ->info('Le service où se rangent les consignes modifiées dans les pages de suivi. Par défaut, la table du paquet.')
                    ->defaultValue('synapse.prompt_store.doctrine')
                ->end()
                ->arrayNode('held_answers')
                    ->info('Les réponses arrêtées sur des gestes, gardées d\'une requête à l\'autre le temps que la personne décide (Conversation\\HeldAnswers).')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('store')
                            ->info('Le service où elles se gardent. Par défaut, la table du paquet.')
                            ->defaultValue('synapse.held_answers.doctrine')
                        ->end()
                        ->integerNode('hours')
                            ->info('Le nombre d\'heures qu\'une réponse se garde avant d\'expirer.')
                            ->min(1)
                            ->defaultValue(HeldAnswers::HOURS)
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('output')
                    ->info('Le garde-fou de sortie : ce qu\'une réponse ne montre jamais.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->arrayNode('hosts')
                            ->info('Les hôtes de l\'application : un lien vers l\'un d\'eux sans route qui y réponde est réduit à son libellé, comme un chemin de l\'application. Les liens vers d\'autres sites ne sont jamais touchés.')
                            ->scalarPrototype()->cannotBeEmpty()->end()
                        ->end()
                    ->end()
                ->end()
                ->scalarNode('initiatives')
                    ->info('Le service où s\'inscrit chaque passage d\'un réveil (Initiatives). Par défaut, la table du paquet.')
                    ->defaultValue('synapse.initiatives.doctrine')
                ->end()
                ->scalarNode('kept_words')
                    ->info('Le service où se gardent les mots qu\'un réveil à deux étages garde pour plus tard (KeptWords). Par défaut, la table du paquet.')
                    ->defaultValue('synapse.kept_words.doctrine')
                ->end()
                ->scalarNode('mcp_calls')
                    ->info('Le service où s\'inscrivent les appels reçus par le serveur MCP. Par défaut, la table du paquet.')
                    ->defaultValue('synapse.mcp_calls.doctrine')
                ->end()
                ->scalarNode('conversations')
                    ->info('Le service où se rangent les fils de discussion et leurs messages. Par défaut, les tables du paquet.')
                    ->defaultValue('synapse.conversations.doctrine')
                ->end()
                ->scalarNode('conversation_cipher')
                    ->info('Le service de l\'application qui chiffre ce que disent les conversations avant qu\'elles se rangent dans les tables du paquet (ConversationCipher) : messages, noms, résumés, pièces jointes, réponses en attente d\'un accord. La recherche par les mots dans les fils se ferme alors. Nul : elles se rangent en clair.')
                    ->defaultNull()
                ->end()
                ->scalarNode('answer_queue')
                    ->info('La file à qui la discussion confie ses réponses, pour qu\'elles se fassent hors de la requête (un worker qui a les clés) : « messenger » pour Symfony Messenger (le message AnswerInBackground, à router vers un transport asynchrone), ou le service d\'une AnswerQueue de l\'application. Nul : la réponse se fait pendant la requête.')
                    ->defaultNull()
                ->end()
                ->scalarNode('summary_purpose')
                    ->info('La valeur de l\'usage qui résume le début des fils trop longs. Nul : ce début n\'est plus montré au modèle, qui le sait.')
                    ->defaultNull()
                ->end()
                ->scalarNode('title_purpose')
                    ->info('La valeur de l\'usage qui écrit le titre des fils, une fois la réponse partie, pendant leurs trois premiers échanges. Un titre choisi par la personne reste. Nul : un fil porte le début de son premier message.')
                    ->defaultNull()
                ->end()
                ->arrayNode('bench')
                    ->info('Le banc d\'essai, joué par la commande synapse:bench.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('judge_purpose')
                            ->info('La valeur de l\'usage qui juge une réponse contre la réponse attendue. Nul : un cas qui en attend une ne peut pas réussir.')
                            ->defaultNull()
                        ->end()
                    ->end()
                ->end()
                ->scalarNode('tool_access')
                    ->info('Le service qui dit si la personne peut utiliser un outil. Par défaut, l\'attribut ToolPermission des outils, accordé par la sécurité de Symfony.')
                    ->defaultValue('synapse.tool_access.permission')
                ->end()
                ->arrayNode('tool_permissions')
                    ->info('Le droit demandé par un outil, par son nom, quand sa classe ne le déclare pas : un outil du paquet, par exemple.')
                    ->useAttributeAsKey('tool')
                    ->normalizeKeys(false)
                    ->scalarPrototype()->cannotBeEmpty()->end()
                ->end()
                ->arrayNode('tool_places')
                    ->info('Les endroits où chaque outil est proposé, par son nom : « assistant_projet », « mcp »… Vide par défaut : chaque outil est proposé partout. Placé, un outil qui n\'est nulle part, ou un nom qui n\'est celui d\'aucun outil, empêche l\'application de démarrer.')
                    ->useAttributeAsKey('tool')
                    ->normalizeKeys(false)
                    ->arrayPrototype()->scalarPrototype()->cannotBeEmpty()->end()->end()
                ->end()
                ->arrayNode('tool_groups')
                    ->info('Les groupes sous lesquels la page « Outils et options » range les outils : le nom du groupe, puis ses outils, par leur nom. « Notes: [add_note, tick_step] ». Un outil dans aucun groupe se range sous « Autres outils ». Vide par défaut : une seule liste.')
                    ->useAttributeAsKey('group')
                    ->normalizeKeys(false)
                    ->arrayPrototype()->scalarPrototype()->cannotBeEmpty()->end()->end()
                ->end()
                ->arrayNode('mcp_oauth')
                    ->info('Le serveur OAuth qui laisse un connecteur, celui de claude.ai par exemple, agir au nom d\'une personne qui l\'a autorisé. Coupé par défaut ; il demande le paquet league/oauth2-server-bundle.')
                    ->canBeEnabled()
                    ->children()
                        ->scalarNode('application')->info('Le nom de l\'application, tel que la personne le connaît, sur l\'écran d\'accord.')->defaultValue('l\'application')->cannotBeEmpty()->end()
                        ->arrayNode('callbacks')
                            ->info('Les seules adresses de retour qu\'un client peut inscrire, comparées au caractère près.')
                            ->scalarPrototype()->cannotBeEmpty()->end()
                            ->requiresAtLeastOneElement()
                            ->defaultValue(['https://claude.ai/api/mcp/auth_callback', 'https://claude.com/api/mcp/auth_callback'])
                        ->end()
                        ->arrayNode('scopes')
                            ->info('Les portées qu\'un jeton peut porter ; ce sont celles de league_oauth2_server.scopes.available.')
                            ->scalarPrototype()->cannotBeEmpty()->end()
                            ->requiresAtLeastOneElement()
                            ->defaultValue(['mcp'])
                        ->end()
                        ->scalarNode('resource_route')->info('La route du serveur MCP de l\'application.')->defaultValue('mcp')->cannotBeEmpty()->end()
                        ->integerNode('registrations_per_hour')->info('Le plus d\'inscriptions de clients qu\'une même adresse IP fait en une heure.')->defaultValue(10)->min(1)->end()
                        ->scalarNode('user_provider')->info('Le service qui retrouve le compte d\'un jeton.')->defaultValue('security.user_providers')->cannotBeEmpty()->end()
                    ->end()
                ->end()
                ->scalarNode('mcp_instructions')
                    ->info('Ce que le serveur MCP dit de lui-même à la connexion. Le paquet y ajoute la liste des fiches de méthode et les protections ; la fabrique du serveur passe par ArnaudMoncondhuy\\Synapse\\Bridge\\Mcp\\ServerInstructions::fit.')
                    ->defaultValue('')
                ->end()
                ->booleanNode('mcp_server')
                    ->info('Si le serveur MCP de l\'application reçoit les outils de l\'assistant, avec les mêmes droits. Faux par défaut : une application qui sert déjà ses outils par MCP ne les verrait pas en double.')
                    ->defaultFalse()
                ->end()
                ->arrayNode('mcp_clients')
                    ->info('Les serveurs MCP distants dont les outils s\'offrent à l\'assistant, par leur nom (lettres minuscules, chiffres, « _ »). Aucun par défaut ; il demande le paquet symfony/http-client.')
                    ->useAttributeAsKey('name')
                    ->normalizeKeys(false)
                    ->arrayPrototype()
                        ->children()
                            ->scalarNode('url')->info('Son adresse, en HTTP « streamable » : https://… (ou http:// sur le réseau de l\'application).')->isRequired()->cannotBeEmpty()->end()
                            ->scalarNode('title')->info('Son nom lisible, que le modèle et la personne lisent. Par défaut, son nom.')->defaultNull()->end()
                            ->scalarNode('prefix')->info('Ce qui précède le nom de chacun de ses outils, pour le modèle. Par défaut, son nom suivi de « _ ».')->defaultNull()->end()
                            ->scalarNode('permission')->info('Le droit que ses outils demandent, comme ToolPermission : un attribut de la sécurité, ou « anyone ».')->isRequired()->cannotBeEmpty()->end()
                            ->arrayNode('places')
                                ->info('Les endroits où ses outils sont proposés, quand l\'application place ses outils (tool_places) ; jamais « mcp ».')
                                ->scalarPrototype()->cannotBeEmpty()->end()
                            ->end()
                            ->booleanNode('contacts')->info('Si le modèle reçoit les courriels et les téléphones de ses réponses, masqués sinon.')->defaultFalse()->end()
                            ->floatNode('timeout')->info('Le plus long qu\'un échange attend, en secondes.')->defaultValue(10.0)->min(1.0)->end()
                            ->integerNode('list_for')->info('Combien de secondes sa liste d\'outils se garde.')->defaultValue(300)->min(0)->end()
                            ->integerNode('max_bytes')->info('La plus grande réponse lue, en octets.')->defaultValue(10_000_000)->min(1000)->end()
                        ->end()
                    ->end()
                ->end()
                ->scalarNode('mcp_credentials')
                    ->info('Le service de l\'application qui donne les en-têtes d\'un serveur MCP distant (McpServerCredentials). Par défaut, le service déclaré sous le nom de l\'interface, s\'il existe ; sans lui, les serveurs sont appelés sans en-tête.')
                    ->defaultNull()
                ->end()
                ->arrayNode('added_servers')
                    ->info('Les serveurs MCP que chaque personne ajoute pour elle seule (Bridge\\Mcp\\ServerConnections). Éteint par défaut ; il demande le paquet symfony/http-client.')
                    ->canBeEnabled()
                    ->children()
                        ->scalarNode('permission')->info('Le droit que leurs outils demandent, comme ToolPermission : un attribut de la sécurité, ou « anyone ».')->defaultNull()->end()
                        ->arrayNode('places')
                            ->info('Les endroits où leurs outils sont proposés, quand l\'application place ses outils (tool_places) ; jamais « mcp ».')
                            ->scalarPrototype()->cannotBeEmpty()->end()
                        ->end()
                        ->arrayNode('internal')
                            ->info('Les adresses du réseau de l\'application qu\'une personne peut ajouter, chacune par son origine entière : « http://192.168.1.20:8123 ». Aucune par défaut : seules les adresses publiques en https.')
                            ->scalarPrototype()->end()
                        ->end()
                        ->integerNode('per_person')->info('Combien de serveurs une personne peut ajouter.')->defaultValue(20)->min(1)->end()
                        ->scalarNode('application')->info('Le nom sous lequel l\'application se présente aux services qui l\'inscrivent.')->defaultValue('Synapse')->cannotBeEmpty()->end()
                        ->booleanNode('contacts')->info('Si le modèle reçoit les courriels et les téléphones de leurs réponses, masqués sinon.')->defaultFalse()->end()
                        ->floatNode('timeout')->info('Le plus long qu\'un échange dure, en secondes.')->defaultValue(10.0)->min(1.0)->max(60.0)->end()
                        ->integerNode('max_bytes')->info('La plus grande réponse lue, en octets.')->defaultValue(2_000_000)->min(1000)->end()
                        ->integerNode('list_for')->info('Combien de secondes la liste d\'outils d\'un serveur se garde.')->defaultValue(300)->min(0)->end()
                        ->scalarNode('seal')->info('Le service qui chiffre leurs clés (SecretSeal). Par défaut, celui déclaré sous le nom de l\'interface, sinon celui du paquet, tiré de kernel.secret.')->defaultNull()->end()
                        ->scalarNode('store')->info('Le service où ils se rangent (AddedServers). Par défaut, la table du paquet.')->defaultValue('synapse.added_servers.doctrine')->end()
                        ->scalarNode('http_client')->info('Le client HTTP qui les appelle, sous les gardes du paquet. Par défaut, un client à eux seuls, qu\'aucun relevé de l\'application ne lit.')->defaultValue('synapse.added_servers.http')->end()
                    ->end()
                ->end()
                ->arrayNode('common_tools')
                    ->info('Les outils du paquet que l\'application propose au modèle, par leur nom. Aucun par défaut : un outil commun ne se montre que demandé ici.')
                    ->enumPrototype()->values(self::COMMON_TOOLS)->end()
                ->end()
                ->scalarNode('guides')
                    ->info('Le dossier des fiches de méthode, un fichier Markdown par fiche, que lit l\'outil read_guide.')
                    ->defaultNull()
                ->end()
                ->scalarNode('speech_purpose')
                    ->info('La valeur de l\'usage qui lit les réponses à voix haute, dont le rôle est « voice ». Nul : la fenêtre ne parle pas.')
                    ->defaultNull()
                ->end()
                ->scalarNode('image_purpose')
                    ->info('La valeur de l\'usage qui dessine les images, dont le rôle est « image », pour l\'outil generate_image.')
                    ->defaultNull()
                ->end()
                ->scalarNode('research_purpose')
                    ->info('La valeur de l\'usage qui cherche sur internet pour l\'outil search_web, d\'un rôle de texte (rapide, courant, puissant).')
                    ->defaultNull()
                ->end()
                ->scalarNode('code_sandbox')
                    ->info('Le chemin de la prise du bac à sable (sandbox/compose.yaml), où l\'outil run_code fait exécuter ses programmes Python : « /run/code-sandbox/socket ». Nul ou vide : l\'outil ne se présente pas.')
                    ->defaultNull()
                ->end()
                ->scalarNode('browser')
                    ->info('Le chemin de la prise du navigateur (browser/compose.yaml), où l\'outil browse_web fait ouvrir de vraies pages : « /run/browser/socket ». Nul ou vide : l\'outil ne se présente pas.')
                    ->defaultNull()
                ->end()
                ->scalarNode('browsing_purpose')
                    ->info('La valeur de l\'usage de l\'assistant qui lit les pages pour l\'outil browse_web, d\'un rôle de texte (rapide, courant, puissant).')
                    ->defaultNull()
                ->end()
                ->arrayNode('web_research')
                    ->info('La recherche sur internet qui ne reçoit que ses propres mots (Agent\\WebResearch, outil search_web).')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('manner')
                            ->info('Une phrase ajoutée à sa consigne sur la façon de s\'adresser à la personne : « Tutoie la personne. », « Vouvoie la personne. ». Nulle : rien n\'est ajouté.')
                            ->defaultNull()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('chat')
                    ->info('La fenêtre de discussion : ses pages et les éléments que les gabarits posent.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('setup')
                            ->info('Le service qui implémente ArnaudMoncondhuy\\Synapse\\ChatSetup. Nul : pas de fenêtre de discussion.')
                            ->defaultNull()
                        ->end()
                        ->scalarNode('layout')
                            ->info('Le gabarit de l\'application que la page entière de discussion étend.')
                            ->defaultValue('base.html.twig')
                            ->cannotBeEmpty()
                        ->end()
                        ->booleanNode('while_answering')
                            ->info('Si la personne peut écrire pendant qu\'une réponse se fait dans le fil : chaque message attend la sienne. Demande synapse.answer_queue. Faux : un message envoyé pendant une réponse est refusé.')
                            ->defaultFalse()
                        ->end()
                        ->arrayNode('files')
                            ->info('Les fichiers joints à la discussion, dans la fenêtre comme par l\'API du téléphone.')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->integerNode('max_bytes')->info('Ce qu\'un fichier pèse au plus, en octets. PHP doit en laisser passer autant (upload_max_filesize, post_max_size).')->defaultValue(ChatFiles::MAX_BYTES)->min(1)->end()
                                ->arrayNode('types')
                                    ->info('Les types admis en plus des images, des PDF et des sons du téléphone : « text/plain », « text/* », ou « */* » pour tous. Le modèle reçoit le fichier tel quel, sauf si l\'application l\'a lu.')
                                    ->scalarPrototype()
                                        ->validate()->ifTrue(static fn (mixed $type): bool => !\is_string($type) || 1 !== preg_match('#^(\*/\*|[a-z0-9][a-z0-9.+-]*/(\*|[a-z0-9][a-z0-9.+-]*))$#', $type))->thenInvalid('%s n\'est pas un type de fichier : « text/plain », « text/* » ou « */* », en minuscules.')->end()
                                    ->end()
                                ->end()
                            ->end()
                        ->end()
                        ->arrayNode('api')
                            ->info('L\'API du téléphone.')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->booleanNode('speak')->info('Si l\'API fait parler la voix à la demande : POST /voix, et la voix d\'une réponse la première fois qu\'on la demande. Faux : elle ne rend que les sons déjà gardés.')->defaultTrue()->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('traces')
                    ->info('La trace complète de chaque appel — consigne, messages, outils, réponse, échange brut —, rangée à part du journal, secrets masqués, et lue dans le détail d\'un appel.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('enabled')
                            ->info('Si les traces s\'écrivent. Nul : seulement quand l\'application tourne en mode de mise au point (kernel.debug), jamais en production sans le demander.')
                            ->defaultNull()
                        ->end()
                        ->integerNode('keep_days')
                            ->info('Combien de jours une trace se garde avant de s\'effacer.')
                            ->min(1)
                            ->defaultValue(7)
                        ->end()
                        ->scalarNode('store')
                            ->info('Le service où se rangent les traces. Par défaut, la table du paquet.')
                            ->defaultValue('synapse.call_traces.doctrine')
                        ->end()
                        ->arrayNode('http_clients')
                            ->info('Les clients HTTP des plateformes dont l\'échange brut entre dans la trace, par leur identifiant de service. Ceux de Vertex AI et d\'OVH servis par le paquet y entrent d\'office.')
                            ->scalarPrototype()->cannotBeEmpty()->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('admin')
                    ->info('Les pages de suivi de l\'IA : vue d\'ensemble, journal des appels, dépenses et réglages. Elles ne répondent que si l\'application importe leurs adresses.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('layout')
                            ->info('Le gabarit de l\'application que les pages étendent.')
                            ->defaultValue('base.html.twig')
                            ->cannotBeEmpty()
                        ->end()
                        ->scalarNode('role')
                            ->info('Le droit qu\'il faut pour ouvrir les pages, accordé par la sécurité de Symfony. Nul : l\'application garde elle-même leurs adresses.')
                            ->defaultValue('ROLE_ADMIN')
                        ->end()
                        ->arrayNode('tabs')
                            ->info('Les onglets que l\'application ajoute après ceux du paquet, chacun vers une de ses pages : son nom lu à l\'écran et sa route, sans paramètres.')
                            ->arrayPrototype()
                                ->children()
                                    ->scalarNode('label')->isRequired()->cannotBeEmpty()->end()
                                    ->scalarNode('route')->isRequired()->cannotBeEmpty()->end()
                                ->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('tasks')
                    ->info('Les tâches : celles que l\'application déclare (TaskList), et ce que l\'assistant programme avec l\'outil schedule_task, que synapse:tasks:run fait passer.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('timezone')->info('Le fuseau des heures des tâches. Nul : celui de PHP (date.timezone).')->defaultNull()->end()
                        ->integerNode('per_day')->info('Le plus de tâches programmées par personne sur vingt-quatre heures.')->defaultValue(10)->min(1)->end()
                        ->integerNode('active')->info('Le plus de tâches en cours pour une personne.')->defaultValue(20)->min(1)->end()
                        ->integerNode('shortest_interval')->info('L\'intervalle le plus court d\'une tâche répétée, en minutes.')->defaultValue(60)->min(1)->end()
                        ->scalarNode('purpose')->info('La valeur de l\'usage sous lequel passe tout ce que l\'assistant programme. Nul : celui de la réponse qui l\'a programmé.')->defaultNull()->end()
                        ->scalarNode('instructions')->info('La consigne de l\'application quand passe ce que l\'assistant a programmé : qui est l\'assistant, pour qui il travaille.')->defaultValue('')->end()
                        ->scalarNode('store')->info('Le service où se range ce que l\'assistant programme (ScheduledTasks). Par défaut, la table du paquet.')->defaultValue('synapse.scheduled_tasks.doctrine')->end()
                        ->scalarNode('passes')->info('Le service où se rangent les passages des tâches déclarées que le paquet fait passer (TaskPasses). Par défaut, la table du paquet.')->defaultValue('synapse.task_passes.doctrine')->end()
                    ->end()
                ->end()
                ->arrayNode('file_text')
                    ->info('La lecture du texte des fichiers sur le serveur, sans IA (FileText) : un PDF par pdftotext (poppler, avec symfony/process), un fichier de texte tel quel.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('service')->info('Le service qui lit. Par défaut, pdftotext dans un processus à part, sans l\'environnement de l\'application.')->defaultValue('synapse.file_text.poppler')->cannotBeEmpty()->end()
                        ->integerNode('pages')->info('Les pages d\'un PDF lues au plus.')->defaultValue(PopplerFileText::PAGES)->min(1)->end()
                        ->integerNode('length')->info('Les caractères gardés au plus ; au-delà, le texte se coupe.')->defaultValue(PopplerFileText::LENGTH)->min(100)->end()
                        ->integerNode('seconds')->info('Le plus long qu\'une lecture dure, en secondes.')->defaultValue(PopplerFileText::SECONDS)->min(1)->end()
                        ->booleanNode('chat')->info('Si un PDF joint à la discussion se lit sur le serveur : son texte part alors au modèle à la place du document. Faux par défaut.')->defaultFalse()->end()
                    ->end()
                ->end()
                ->scalarNode('transcription_purpose')
                    ->info('La valeur de l\'usage qui écrit ce que dit un son (Agent\\Transcriber), d\'un rôle de texte, dont les besoins (NeedsAbilities) disent « audio ». Nul : pas de transcription.')
                    ->defaultNull()
                ->end()
                ->arrayNode('questions')
                    ->info('La file des questions laissées aux personnes hors de la discussion (Agent\\QuestionQueue, outil leave_question).')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('store')->info('Le service où elles se rangent (Questions). Par défaut, la table du paquet.')->defaultValue('synapse.questions.doctrine')->cannotBeEmpty()->end()
                        ->integerNode('open')->info('Les questions ouvertes à la fois, au plus, par personne, remises à plus tard comprises.')->defaultValue(QuestionQueue::OPEN)->min(1)->end()
                        ->integerNode('expire_days')->info('Les jours qu\'une question reste ouverte sans réponse.')->defaultValue(QuestionQueue::EXPIRE_DAYS)->min(1)->end()
                    ->end()
                ->end()
                ->scalarNode('bursts')
                    ->info('Le service où se tiennent les rafales, pour le recalcul unique après une rafale (Bursts). Par défaut, la table du paquet.')
                    ->defaultValue('synapse.bursts.doctrine')
                    ->cannotBeEmpty()
                ->end()
                ->arrayNode('mcp_agents')
                    ->info('Le suivi des agents qui appellent le serveur MCP : leur dernier passage et leurs adresses (Bridge\\Mcp\\AgentWatch).')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('store')->info('Le service où se gardent les passages (McpAgents). Par défaut, la table du paquet.')->defaultValue('synapse.mcp_agents.doctrine')->cannotBeEmpty()->end()
                        ->scalarNode('agent')->info('Le service qui nomme l\'agent d\'une requête (McpCallAgent). Par défaut, le client OAuth du jeton, ou la personne du jeton.')->defaultNull()->end()
                        ->scalarNode('alerts')->info('Le service qui prévient d\'une adresse nouvelle (McpAgentAlerts). Par défaut, le service déclaré sous le nom de l\'interface, s\'il existe ; sans lui, un avertissement au journal.')->defaultNull()->end()
                        ->integerNode('days')->info('Combien de jours une adresse reste connue sans passage.')->defaultValue(AgentWatch::DAYS)->min(1)->end()
                    ->end()
                ->end()
                ->arrayNode('working_hours')
                    ->info('Les heures où un rendez-vous peut se prendre, pour l\'outil find_free_slots.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('timezone')->defaultValue('Europe/Paris')->end()
                        ->arrayNode('days')->info('Du lundi (1) au dimanche (7).')->integerPrototype()->min(1)->max(7)->end()->defaultValue([1, 2, 3, 4, 5])->end()
                        ->scalarNode('from')->defaultValue('09:00')->end()
                        ->scalarNode('to')->defaultValue('18:00')->end()
                    ->end()
                ->end()
            ->end();
    }

    /**
     * Range les tables du paquet auprès de Doctrine, et son comportement de discussion parmi ceux
     * que StimulusBundle balaye.
     *
     * Le défaut de StimulusBundle — `assets/controllers` — cesse de s'appliquer dès qu'une
     * configuration nomme la clé : on le reprend quand personne ne l'a encore nommée.
     */
    public function prependExtension(ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        if ($builder->hasExtension('stimulus')) {
            $named = false;

            foreach ($builder->getExtensionConfig('stimulus') as $stimulus) {
                $named = $named || (\is_array($stimulus) && isset($stimulus['controller_paths']));
            }

            $paths = $named ? [] : ['%kernel.project_dir%/assets/controllers'];
            $paths[] = $this->getPath().'/public/controllers';
            $builder->prependExtensionConfig('stimulus', ['controller_paths' => $paths]);
        }

        if (!$builder->hasExtension('doctrine')) {
            return;
        }

        $builder->prependExtensionConfig('doctrine', [
            'orm' => [
                // Sous le nom du bundle, la déclaration remplace celle que `auto_mapping` devinerait.
                'mappings' => [
                    'SynapseBundle' => [
                        'type' => 'xml',
                        'dir' => $this->getPath().'/config/doctrine',
                        'prefix' => __NAMESPACE__,
                        'is_bundle' => false,
                    ],
                ],
            ],
        ]);
    }

    /**
     * @param array{purposes: string, declaration: ?string, platforms: list<string>, platform_labels: array<string, string>, vertex?: array{project_id?: string, keys?: string, http_client: string}, ovh?: array{api_key?: string, keys?: string, http_client: string}, safeguards: string, protections: array<string, array{label: string, description: string, guards: ?string, risk: ?string}>, call_log: string, settings_store: string, missing_reports: string, model_rests: string, gestures: string, gesture_names: array<string, string>, referenced_files: ?string, memories: string, facts: array{store: string, evidence_kinds: array<string, array{rank: string, source: bool, label: ?string}>, resolver: ?string, revision: array{retained: int, changes: int, merged: int}}, memory: array{chunks: string, table: string, text_search: string, dimensions: int, purpose: ?string, embeddings: ?string, search_share: float, sources: ?string, favoured: ?string, timezone: string}, feature_choices: string, tool_choices: string, prompt_store: string, held_answers: array{store: string, hours: int}, initiatives: string, kept_words: string, mcp_calls: string, conversations: string, conversation_cipher: string|null, answer_queue: ?string, summary_purpose: ?string, title_purpose: ?string, output: array{hosts: list<string>}, bench: array{judge_purpose: ?string}, tool_access: string, tool_permissions: array<string, string>, tool_places: array<string, list<string>>, tool_groups: array<string, list<string>>, mcp_instructions: string, mcp_server: bool, mcp_clients: array<string, array{url: string, title: ?string, prefix: ?string, permission: string, places: list<string>, contacts: bool, timeout: float, list_for: int, max_bytes: int}>, mcp_credentials: ?string, added_servers: array{enabled: bool, permission: ?string, places: list<string>, internal: list<string>, per_person: int, application: string, contacts: bool, timeout: float, max_bytes: int, list_for: int, seal: ?string, store: string, http_client: string}, mcp_oauth: array{enabled: bool, application: string, callbacks: list<non-empty-string>, scopes: list<non-empty-string>, resource_route: string, registrations_per_hour: int, user_provider: string}, common_tools: list<string>, guides: ?string, image_purpose: ?string, research_purpose: ?string, code_sandbox: ?string, browser: ?string, browsing_purpose: ?string, web_research: array{manner: ?string}, speech_purpose: ?string, chat: array{setup: ?string, layout: string, while_answering: bool, files: array{max_bytes: int, types: list<string>}, api: array{speak: bool}}, admin: array{layout: string, role: ?string, tabs: list<array{label: string, route: string}>}, traces: array{enabled: ?bool, keep_days: int, store: string, http_clients: list<string>}, working_hours: array{timezone: string, days: list<int>, from: string, to: string}, tasks: array{timezone: ?string, per_day: int, active: int, shortest_interval: int, purpose: ?string, instructions: string, store: string, passes: string}, file_text: array{service: string, pages: int, length: int, seconds: int, chat: bool}, transcription_purpose: ?string, questions: array{store: string, open: int, expire_days: int}, bursts: string, mcp_agents: array{store: string, agent: ?string, alerts: ?string, days: int}} $config
     */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $faults = [...SettingsFaults::ofPurposes($config['purposes']), ...self::imagePurposeFaults($config['purposes'], $config['image_purpose']), ...self::summaryPurposeFaults($config['purposes'], $config['summary_purpose']), ...self::textPurposeFaults($config['purposes'], 'title_purpose', $config['title_purpose'], 'écrit le titre des fils'), ...self::judgePurposeFaults($config['purposes'], $config['bench']['judge_purpose']), ...self::speechPurposeFaults($config['purposes'], $config['speech_purpose']), ...self::textPurposeFaults($config['purposes'], 'research_purpose', $config['research_purpose'], 'cherche sur internet'), ...self::textPurposeFaults($config['purposes'], 'browsing_purpose', $config['browsing_purpose'], 'lit des pages web'), ...self::transcriptionPurposeFaults($config['purposes'], $config['transcription_purpose'])];

        if ([] !== $faults) {
            throw new InvalidConfigurationException("La configuration synapse ne permet pas de nommer chaque appel :\n  - ".implode("\n  - ", $faults));
        }

        if (null !== $config['tasks']['purpose'] && is_subclass_of($config['purposes'], Purpose::class) && null === $config['purposes']::tryFrom($config['tasks']['purpose'])) {
            throw new InvalidConfigurationException(\sprintf('synapse.tasks.purpose nomme l\'usage « %s », que %s ne déclare pas.', $config['tasks']['purpose'], $config['purposes']));
        }

        $missing = self::commonToolFaults($config['common_tools'], $config['guides'], $config['image_purpose'], $config['research_purpose'], $config['browsing_purpose']);

        if ([] !== $missing) {
            throw new InvalidConfigurationException("Un outil commun demandé sous synapse.common_tools n'a pas ce qu'il lui faut :\n  - ".implode("\n  - ", $missing));
        }

        $services = $container->services();

        $services->set(UseApplicationClockPass::CLOCK, NativeClock::class);
        $clock = service(UseApplicationClockPass::CLOCK);

        $tracing = $config['traces']['enabled'] ?? (bool) $builder->getParameter('kernel.debug');
        $builder->setParameter('synapse.traces', $tracing);
        $builder->setParameter(RefuseUnplacedToolsPass::PARAMETER, $config['tool_places']);

        if ('synapse.tool_access.permission' === $config['tool_access']) {
            $builder->setParameter(RefuseToolsWithoutPermissionPass::PARAMETER, $config['tool_permissions']);
        }

        $services->set('synapse.call_traces.doctrine', DoctrineCallTraces::class)
            ->args([service('doctrine.dbal.default_connection')]);
        $services->alias(CallTraces::class, $config['traces']['store']);
        $builder->setParameter('synapse.traces_days', $config['traces']['keep_days']);
        $services->set('synapse.command.traces_purge', PurgeTracesCommand::class)
            ->args([service(CallTraces::class), $clock, $config['traces']['keep_days']])
            ->tag('console.command');

        if ($tracing) {
            $services->set(Tracer::class)
                ->args([service(CallTraces::class), $clock, $config['traces']['keep_days'], service('logger')->nullOnInvalid()])
                ->tag('kernel.reset', ['method' => 'reset'])
                ->tag('monolog.logger', ['channel' => 'synapse']);

            foreach ($config['traces']['http_clients'] as $client) {
                $services->set('synapse.tracing.'.$client, TracingHttpClient::class)
                    ->decorate($client)
                    ->args([service('.inner'), service(Tracer::class)]);
            }
        }

        $regional = [];

        if (isset($config['vertex'])) {
            $this->loadVertex($config['vertex'], $services, $clock, $tracing);
            $config['platforms'][] = self::VERTEX_PLATFORM;
            $regional[] = self::VERTEX_PLATFORM;
        }

        if (isset($config['ovh'])) {
            $this->loadOvh($config['ovh'], $services, $tracing);
            $config['platforms'][] = self::OVH_PLATFORM;
        }

        $platforms = array_values(array_unique($config['platforms']));
        $builder->setParameter('synapse.platforms', $platforms);
        $builder->setParameter('synapse.platform_labels', $config['platform_labels']);
        $builder->setParameter('synapse.tool_groups', $config['tool_groups']);

        $services->set('synapse.call_log.doctrine', DoctrineCallLog::class)
            ->args([service('doctrine.dbal.default_connection')]);

        $services->set('synapse.settings_store.doctrine', DoctrineSettingsStore::class)
            ->args([service('doctrine.dbal.default_connection')])
            ->tag('kernel.reset', ['method' => 'reset']);

        $services->alias(CallLog::class, $config['call_log']);
        $services->alias(SettingsStore::class, $config['settings_store']);

        $services->set('synapse.feature_choices.doctrine', DoctrineFeatureChoices::class)
            ->args([service('doctrine.dbal.default_connection')]);
        $services->alias(FeatureChoices::class, $config['feature_choices']);
        $services->set('synapse.tool_choices.doctrine', DoctrineToolChoices::class)
            ->args([service('doctrine.dbal.default_connection')]);
        $services->alias(ToolChoices::class, $config['tool_choices']);
        $services->set('synapse.prompt_store.doctrine', DoctrinePromptStore::class)
            ->args([service('doctrine.dbal.default_connection')])
            ->tag('kernel.reset', ['method' => 'reset']);
        $services->alias(PromptStore::class, $config['prompt_store']);
        $services->set(Prompts::class)
            ->public()
            ->args([tagged_iterator(self::PROMPT_LIST_TAG), service(PromptStore::class), service(Brief::class)]);
        $services->set(PromptEditor::class)
            ->args([service(Prompts::class), service(PromptStore::class), $clock]);
        $services->set('synapse.held_answers.doctrine', DoctrineHeldAnswerStore::class)
            ->args([service('doctrine.dbal.default_connection'), service('synapse.conversation_vault')]);
        $services->alias(HeldAnswerStore::class, $config['held_answers']['store']);
        $services->set(HeldAnswers::class)
            ->args([service(HeldAnswerStore::class), $clock, $config['purposes'], $config['held_answers']['hours']]);
        $services->set(Features::class)->args([service(SettingsStore::class), service(FeatureChoices::class), array_values(array_filter(
            Feature::cases(),
            static fn (Feature $feature): bool => match ($feature) {
                Feature::Voice, Feature::VoiceConversation => null !== $config['speech_purpose'],
                Feature::Memory => \in_array(RememberTool::NAME, $config['common_tools'], true),
                Feature::RunCode => \in_array(CodeSandbox::TOOL, $config['common_tools'], true),
                Feature::BrowseWeb => \in_array(WebBrowser::TOOL, $config['common_tools'], true),
                default => true,
            },
        ))]);

        $services->set(Protections::class)->args([service(SettingsStore::class), $config['protections']]);
        $services->set(PurposeNames::class)->args([$config['purposes']]);

        $services->set(SettingsEditor::class)
            ->args([service(SettingsStore::class), $config['purposes'], $platforms, $clock, $regional, array_keys($config['protections'])]);

        $services->set('synapse.ceilings', Ceilings::class)
            ->args([service(CallLog::class), $clock, service(SettingsStore::class)]);
        $services->alias(Ceilings::class, 'synapse.ceilings')->public();

        $services->set(Gateway::class)
            ->args([
                service(SettingsStore::class),
                new ServiceLocatorArgument(array_combine($platforms, array_map(static fn (string $id): Reference => new Reference($id), $platforms))),
                service('synapse.ceilings'),
                service(CallLog::class),
                $clock,
                service('logger')->nullOnInvalid(),
                $config['safeguards'],
                $tracing ? service(Tracer::class) : null,
                service(Features::class),
                service(FoundSources::class),
                service(PrivateNames::class)->nullOnInvalid(),
                service(ModelRests::class),
                service(ActingAccount::class)->nullOnInvalid(),
            ])
            ->arg('$origins', service(Origins::class))
            ->arg('$brief', service(Brief::class))
            ->arg('$slots', service(CallSlots::class))
            ->arg('$stops', service(StopRequests::class))
            ->arg('$protections', service(Protections::class))
            ->tag('monolog.logger', ['channel' => 'synapse']);
        $services->set(StopRequests::class);
        $services->set(CallSlots::class)->args([service('cache.app')->nullOnInvalid()]);

        // Ce qui a lancé chaque appel : la commande, le message ({@see OriginMiddleware}) ou la page.
        $services->set(Origins::class)->tag('kernel.reset', ['method' => 'reset']);
        // Les morceaux nommés de ce que l'application donne à lire au modèle, le temps d'un passage.
        $services->set(Brief::class)->tag('kernel.reset', ['method' => 'reset']);
        $services->set(OriginOfCommands::class)
            ->args([service(Origins::class)])
            ->tag('kernel.event_listener', ['event' => 'console.command', 'method' => 'onCommand'])
            ->tag('kernel.event_listener', ['event' => 'console.terminate', 'method' => 'onTerminate']);
        $services->set(OriginOfRequests::class)
            ->args([service(Origins::class)])
            ->tag('kernel.event_listener', ['event' => 'kernel.request', 'method' => 'onRequest', 'priority' => OriginOfRequests::PRIORITY])
            ->tag('kernel.event_listener', ['event' => 'kernel.terminate', 'method' => 'onTerminate'])
            ->tag('kernel.reset', ['method' => 'reset']);

        $services->set('synapse.model_rests.doctrine', DoctrineModelRests::class)
            ->args([service('doctrine.dbal.default_connection')]);
        $services->alias(ModelRests::class, $config['model_rests']);

        $services->set('synapse.gestures.doctrine', DoctrineGestures::class)
            ->args([service('doctrine.dbal.default_connection')]);
        $services->alias(Gestures::class, $config['gestures']);
        $services->set(GestureQuota::class)
            ->public()
            ->args([service(Gestures::class), service(SettingsStore::class), $clock, service(ActingAccount::class)->nullOnInvalid()]);

        $services->set(FoundSources::class)->tag('kernel.reset', ['method' => 'reset']);
        $services->set(CallPatience::class);
        $services->set(WebResearch::class)
            ->public()
            ->args([service(Gateway::class), service(PrivateNames::class)->nullOnInvalid(), $config['web_research']['manner'], service(ActingAccount::class)->nullOnInvalid()])
            ->arg('$brief', service(Brief::class))
            ->arg('$protections', service(Protections::class));

        $services->set(StreamedSearches::class)
            ->tag('kernel.event_listener', ['event' => ResultEvent::class, 'priority' => StreamedSearches::PRIORITY]);
        $services->set(KeepInstructions::class)
            ->tag('kernel.event_listener', ['event' => InvocationEvent::class, 'priority' => KeepInstructions::PRIORITY]);

        $this->loadMemory($config, $services, $clock);
        $this->loadAgent($config, $services, $clock, $builder);

        if ($config['mcp_oauth']['enabled']) {
            $this->loadOauth($config['mcp_oauth'], $config['chat']['layout'], $services);
        }

        if (null !== $config['speech_purpose']) {
            $services->set(Speaker::class)
                ->args([service(Gateway::class), inline_service($config['purposes'])->factory([$config['purposes'], 'from'])->args([$config['speech_purpose']]), service(CallPatience::class)])
                ->arg('$brief', service(Brief::class));
        }

        $this->loadChat($config['chat'], $config['admin']['role'], \in_array(RememberTool::NAME, $config['common_tools'], true), $config['referenced_files'], $services, \in_array(ScheduleTaskTool::NAME, $config['common_tools'], true));
        $this->loadAdmin($config['admin'], $config['purposes'], $config['gesture_names'], $config['tool_permissions'], $services, $clock, \in_array(ScheduleTaskTool::NAME, $config['common_tools'], true), array_values(array_filter([$config['image_purpose'], $config['research_purpose'], $config['browsing_purpose'], $config['summary_purpose'], $config['title_purpose'], $config['memory']['purpose']])), $config['tasks']['purpose']);

        $services->set('synapse.command.declaration_check', CheckDeclarationCommand::class)
            ->args([$config['purposes'], $platforms, $clock, $regional, $config['declaration'], service('synapse.toolbox.local')->nullOnInvalid(), array_keys($config['protections'])])
            ->tag('console.command');

        $services->set('synapse.command.import', ImportSettingsCommand::class)
            ->args([service(SettingsEditor::class), service(SettingsStore::class), service(Protections::class)])
            ->tag('console.command');

        $services->set('synapse.command.export', ExportSettingsCommand::class)
            ->args([service(SettingsStore::class)])
            ->tag('console.command');

        $services->set('synapse.command.report', ReportCommand::class)
            ->args([service(CallLog::class), service(SettingsStore::class), $clock, service(PurposeNames::class)])
            ->tag('console.command');

        $services->set(Bench::class)
            ->args([
                service(Assistant::class),
                service(CallLog::class),
                service(SettingsStore::class),
                null === $config['bench']['judge_purpose'] ? null : inline_service(Judge::class)->args([
                    service(Gateway::class),
                    inline_service($config['purposes'])->factory([$config['purposes'], 'from'])->args([$config['bench']['judge_purpose']]),
                    service(Brief::class),
                ]),
                service(Brief::class),
            ]);

        if (class_exists(Yaml::class)) {
            $services->set('synapse.command.bench', BenchCommand::class)
                ->args([service(Bench::class), service(SettingsStore::class), $config['purposes'], service(FormattedBench::class)])
                ->tag('console.command');
        }

        $services->set('synapse.initiatives.doctrine', DoctrineInitiatives::class)
            ->args([service('doctrine.dbal.default_connection')]);
        $services->alias(Initiatives::class, $config['initiatives']);

        $services->set(Waker::class)
            ->args([service(Assistant::class), service(Initiatives::class), $clock, tagged_iterator(self::WAKE_TAG), service(Features::class), service('logger')->nullOnInvalid(), service(ActsForAccount::class)->nullOnInvalid()])
            ->arg('$brief', service(Brief::class));

        $services->set('synapse.kept_words.doctrine', DoctrineKeptWords::class)
            ->args([service('doctrine.dbal.default_connection')]);
        $services->alias(KeptWords::class, $config['kept_words']);

        $services->set(TwoStageWaker::class)
            ->public()
            ->args([
                service(Gateway::class),
                service('synapse.ceilings'),
                service('synapse.toolbox'),
                service(ToolAccess::class),
                service(RunScope::class),
                service(Initiatives::class),
                service(KeptWords::class),
                $clock,
                tagged_iterator(self::TWO_STAGE_WAKE_TAG),
                service('synapse.tasks.timezone'),
                service(Features::class),
                service(GestureQuota::class),
                service(Approvals::class)->nullOnInvalid(),
                service(ToolChoices::class),
                service(ActsForAccount::class)->nullOnInvalid(),
                service('logger')->nullOnInvalid(),
                service(CallLog::class),
            ])
            ->arg('$brief', service(Brief::class))
            ->arg('$protections', service(Protections::class))
            ->tag('monolog.logger', ['channel' => 'synapse']);

        $services->set('synapse.command.wake', WakeCommand::class)
            ->args([service(Waker::class), service(TwoStageWaker::class)])
            ->tag('console.command');

        $this->loadTasks($config, $services, $clock);
        $this->loadApplicationServices($config, $services, $clock);

        $builder->setParameter(ListTablesInUsePass::PARAMETER, self::storedTables($config, $tracing));
        $watched = [AdminController::class, ChatController::class, ApiController::class, MemoryController::class, FeaturesController::class, InitiativesController::class, UsageController::class, MetadataController::class, RegistrationController::class];
        $services->set('synapse.wiring', Wiring::class)
            ->args([
                service_locator([
                    ...array_combine($watched, array_map(static fn (string $class): ReferenceConfigurator => service($class)->ignoreOnInvalid(), $watched)),
                    'router' => service('router')->ignoreOnInvalid(),
                    'twig' => service('twig')->ignoreOnInvalid(),
                    'csrf' => service('security.csrf.token_manager')->ignoreOnInvalid(),
                    'security' => service('security.authorization_checker')->ignoreOnInvalid(),
                    'assets' => service('assets.packages')->ignoreOnInvalid(),
                    'translator' => service('translator.default')->ignoreOnInvalid(),
                    'asset_mapper' => service('asset_mapper')->ignoreOnInvalid(),
                ]),
                service('doctrine.dbal.default_connection')->nullOnInvalid(),
                $config['admin']['role'],
            ])
            ->arg('$encrypted', null === $config['conversation_cipher'] ? null : service(Conversations::class))
            ->arg('$held', null !== $config['conversation_cipher'] && 'synapse.held_answers.doctrine' === $config['held_answers']['store'] ? service('synapse.held_answers.doctrine') : null)
            ->arg('$traces', !$tracing && 'synapse.call_traces.doctrine' === $config['traces']['store'] ? DoctrineCallTraces::TABLE : null)
            ->arg('$clear', array_keys(array_filter([
                'les traces des appels (synapse.traces.enabled: false les coupe, puis bin/console synapse:traces:purge --all les efface)' => $tracing,
                'les notes et les faits retenus' => \in_array(RememberTool::NAME, $config['common_tools'], true),
                'les morceaux où cherche la mémoire' => \in_array(SearchMemoryTool::NAME, $config['common_tools'], true),
                'ce que l\'assistant programme' => \in_array(ScheduleTaskTool::NAME, $config['common_tools'], true),
                'les questions laissées à la personne' => \in_array(QuestionQueue::GESTURE, $config['common_tools'], true),
                'ce que l\'assistant signale lui manquer' => \in_array('report_missing', $config['common_tools'], true),
            ])))
            ->arg('$keyed', service_locator(array_filter([
                self::OVH_PLATFORM => isset($config['ovh']) ? service(self::OVH_PLATFORM) : null,
                self::VERTEX_PLATFORM => isset($config['vertex']) ? service(self::VERTEX_PLATFORM) : null,
            ])))
            ->arg('$settings', service(SettingsStore::class))
            ->arg('$sandbox', \in_array(CodeSandbox::TOOL, $config['common_tools'], true) ? service(CodeSandbox::class) : null)
            ->arg('$browser', \in_array(WebBrowser::TOOL, $config['common_tools'], true) ? service(WebBrowser::class) : null)
            ->arg('$features', service(Features::class))
            ->arg('$layouts', ['admin' => $config['admin']['layout'], 'chat' => $config['chat']['layout']]);
        $services->set('synapse.command.doctor', DoctorCommand::class)
            ->args([service(SettingsEditor::class), service(Gateway::class), service(SettingsStore::class), service('synapse.wiring'), service(Protections::class)])
            ->tag('console.command');
    }

    public function build(ContainerBuilder $container): void
    {
        $container->addCompilerPass(new RefuseUnknownPlatformPass());
        $container->addCompilerPass(new UseApplicationClockPass());
        $container->addCompilerPass(new UseApplicationToolFactoryPass());
        $container->addCompilerPass(new ListTablesInUsePass('synapse.wiring', Wiring::NEEDED, [
            self::WAKE_TAG => [Initiatives::class, ToolChoices::class],
            self::TWO_STAGE_WAKE_TAG => [Initiatives::class, ToolChoices::class, KeptWords::class],
            self::TASK_RUNNER_TAG => [ScheduledTasks::class, TaskPasses::class],
            self::PROMPT_LIST_TAG => [PromptStore::class],
        ]));
        $container->addCompilerPass(new OpenClaudeCatalogPass());
        $container->addCompilerPass(new RefuseUnplacedToolsPass(self::TOOL_TAG), PassConfig::TYPE_BEFORE_REMOVING);
        $container->addCompilerPass(new RefuseToolsWithoutPermissionPass(self::TOOL_TAG), PassConfig::TYPE_BEFORE_REMOVING);
        $container->addCompilerPass(new RefuseToolsWithoutBackendPass([
            'synapse.tool.find_free_slots' => [BusyTimes::class],
            'synapse.tool.generate_image' => [ImageStore::class],
        ]), PassConfig::TYPE_BEFORE_OPTIMIZATION, 10);
        $container->addCompilerPass(new OfferWakesPass(self::WAKE_TAG, self::TWO_STAGE_WAKE_TAG));
        $container->registerForAutoconfiguration(Wake::class)->addTag(self::WAKE_TAG);
        $container->registerForAutoconfiguration(TwoStageWake::class)->addTag(self::TWO_STAGE_WAKE_TAG);
        $container->registerForAutoconfiguration(Helper::class)->addTag(self::HELPER_TAG);
        $container->registerForAutoconfiguration(PromptList::class)->addTag(self::PROMPT_LIST_TAG);
        $container->registerForAutoconfiguration(TaskList::class)->addTag(self::TASK_LIST_TAG);
        $container->registerForAutoconfiguration(TaskRunner::class)->addTag(self::TASK_RUNNER_TAG);
        $container->registerForAutoconfiguration(TaskShowcase::class)->addTag(self::TASK_SHOWCASE_TAG);
        $container->registerForAutoconfiguration(TaskDelivery::class)->addTag(self::TASK_DELIVERY_TAG);
        $container->registerForAutoconfiguration(PlannedSource::class)->addTag(self::PLANNED_TAG);
        $container->registerForAutoconfiguration(TrialCall::class)->addTag(self::TRIAL_CALL_TAG);
        $container->addCompilerPass(new RefuseDelegateWithoutHelpersPass(self::HELPER_TAG), PassConfig::TYPE_BEFORE_REMOVING);
        $container->registerAttributeForAutoconfiguration(AsTool::class, static function (ChildDefinition $definition): void {
            $definition->addTag(self::TOOL_TAG);
        });
    }

    /**
     * Les tables de chaque rangement du paquet, et ce qui les lit : la configuration de l'application,
     * les pages de suivi, ou seulement son propre code.
     *
     * @param array{common_tools: list<string>, mcp_server: bool, mcp_clients: array<string, mixed>, added_servers: array{enabled: bool}, answer_queue: ?string, chat: array{setup: ?string}, memories: string, memory: array{table: string, purpose: ?string, embeddings: ?string}} $config
     *
     * @return array<string, array{store: string, kind: string, tables: list<string>}>
     */
    private static function storedTables(array $config, bool $tracing): array
    {
        $when = static fn (bool $used, string $otherwise = Wiring::OPTIONAL): string => $used ? Wiring::NEEDED : $otherwise;
        $offered = static fn (string $tool): bool => \in_array($tool, $config['common_tools'], true);
        $searched = null !== $config['memory']['purpose'] || null !== $config['memory']['embeddings'] || $offered(SearchMemoryTool::NAME);
        $scheduling = $offered(ScheduleTaskTool::NAME);
        $chat = null !== $config['chat']['setup'] || null !== $config['answer_queue'];
        $remote = [] !== $config['mcp_clients'] || $config['added_servers']['enabled'];
        $stored = [
            SettingsStore::class => ['synapse.settings_store.doctrine', Wiring::NEEDED, DoctrineSettingsStore::TABLE],
            CallLog::class => ['synapse.call_log.doctrine', Wiring::NEEDED, DoctrineCallLog::TABLE],
            ModelRests::class => ['synapse.model_rests.doctrine', Wiring::NEEDED, DoctrineModelRests::TABLE],
            CallTraces::class => ['synapse.call_traces.doctrine', $when($tracing, Wiring::PAGES), DoctrineCallTraces::TABLE],
            Gestures::class => ['synapse.gestures.doctrine', $when($chat || $config['mcp_server'], Wiring::PAGES), DoctrineGestures::TABLE],
            FeatureChoices::class => ['synapse.feature_choices.doctrine', $when($chat), DoctrineFeatureChoices::TABLE],
            ToolChoices::class => ['synapse.tool_choices.doctrine', $when($chat || $remote || $scheduling), DoctrineToolChoices::TABLE],
            PromptStore::class => ['synapse.prompt_store.doctrine', Wiring::OPTIONAL, DoctrinePromptStore::TABLE],
            Conversations::class => ['synapse.conversations.doctrine', $when($chat || $scheduling || $offered('read_attachment')), DoctrineConversations::TABLE, DoctrineConversations::MESSAGES, DoctrineConversations::ATTACHMENTS],
            Facts::class => ['synapse.facts.doctrine', $when($searched || ($offered(RememberTool::NAME) && \in_array($config['memories'], ['synapse.memories.facts', 'synapse.memories.doctrine'], true))), DoctrineFacts::TABLE],
            Initiatives::class => ['synapse.initiatives.doctrine', $when($scheduling), DoctrineInitiatives::TABLE],
            ScheduledTasks::class => ['synapse.scheduled_tasks.doctrine', $when($scheduling, Wiring::PAGES), DoctrineScheduledTasks::TABLE],
            TaskPasses::class => ['synapse.task_passes.doctrine', $when($scheduling, Wiring::PAGES), DoctrineTaskPasses::TABLE],
            MissingReports::class => ['synapse.missing_reports.doctrine', $when($offered('report_missing'), Wiring::PAGES), DoctrineMissingReports::TABLE],
            McpCalls::class => ['synapse.mcp_calls.doctrine', $when($remote || $config['mcp_server'], Wiring::PAGES), DoctrineMcpCalls::TABLE],
            AddedServers::class => ['synapse.added_servers.doctrine', Wiring::NEEDED, DoctrineAddedServers::TABLE],
            HeldAnswerStore::class => ['synapse.held_answers.doctrine', Wiring::OPTIONAL, DoctrineHeldAnswerStore::TABLE],
            KeptWords::class => ['synapse.kept_words.doctrine', Wiring::OPTIONAL, DoctrineKeptWords::TABLE],
            Bursts::class => ['synapse.bursts.doctrine', Wiring::OPTIONAL, DoctrineBursts::TABLE],
            Questions::class => ['synapse.questions.doctrine', $when($offered(QuestionQueue::GESTURE)), DoctrineQuestions::TABLE],
            McpAgents::class => ['synapse.mcp_agents.doctrine', $when($config['mcp_server']), DoctrineMcpAgents::TABLE],
        ];

        if ($searched) {
            $stored[MemoryChunks::class] = ['synapse.memory_chunks.postgres', Wiring::CHUNKS, $config['memory']['table']];
        }

        return array_map(static fn (array $one): array => ['store' => $one[0], 'kind' => $one[1], 'tables' => \array_slice($one, 2)], $stored);
    }

    /**
     * Les services que l'application appelle elle-même : le texte des fichiers, la transcription,
     * la file des questions, les rafales, qui a fixé quoi, le suivi des agents MCP et le banc des
     * appels à format fixe.
     *
     * @param array{purposes: string, common_tools: list<string>, mcp_server: bool, file_text: array{service: string, pages: int, length: int, seconds: int, chat: bool}, transcription_purpose: ?string, questions: array{store: string, open: int, expire_days: int}, bursts: string, mcp_agents: array{store: string, agent: ?string, alerts: ?string, days: int}} $config
     */
    private function loadApplicationServices(array $config, ServicesConfigurator $services, ReferenceConfigurator $clock): void
    {
        $services->set('synapse.file_text.poppler', PopplerFileText::class)
            ->args([$config['file_text']['pages'], $config['file_text']['length'], $config['file_text']['seconds'], service('logger')->nullOnInvalid()])
            ->tag('monolog.logger', ['channel' => 'synapse']);
        $services->alias(FileText::class, $config['file_text']['service']);

        if ($config['file_text']['chat']) {
            $services->set(FileReading::class)->args([service(FileText::class)]);
        }

        if (null !== $config['transcription_purpose']) {
            $services->set(Transcriber::class)
                ->public()
                ->args([service(Gateway::class), inline_service($config['purposes'])->factory([$config['purposes'], 'from'])->args([$config['transcription_purpose']])])
                ->arg('$brief', service(Brief::class));
        }

        $services->set('synapse.questions.doctrine', DoctrineQuestions::class)
            ->args([service('doctrine.dbal.default_connection')]);
        $services->alias(Questions::class, $config['questions']['store']);
        $services->set(QuestionQueue::class)
            ->args([service(Questions::class), $clock, service(GestureQuota::class), $config['questions']['open'], $config['questions']['expire_days']]);

        if (\in_array(QuestionQueue::GESTURE, $config['common_tools'], true)) {
            $services->set('synapse.tool.leave_question', LeaveQuestionTool::class)
                ->args([service(QuestionQueue::class)])
                ->tag(self::TOOL_TAG);
        }

        $services->set('synapse.bursts.doctrine', DoctrineBursts::class)
            ->args([service('doctrine.dbal.default_connection')]);
        $services->alias(Bursts::class, $config['bursts']);

        if (interface_exists(MessageBusInterface::class)) {
            $services->set(BurstMiddleware::class)->args([service(Bursts::class), $clock]);
            $services->set(OriginMiddleware::class)->args([service(Origins::class)]);
            $services->set(BurstDispatcher::class)->args([service(MessageBusInterface::class), service(Bursts::class), $clock]);
        }

        $services->set(Authorship::class)
            ->args([service(RunScope::class)])
            ->tag('kernel.reset', ['method' => 'reset']);

        $services->set('synapse.mcp_agents.doctrine', DoctrineMcpAgents::class)
            ->args([service('doctrine.dbal.default_connection')]);
        $services->alias(McpAgents::class, $config['mcp_agents']['store']);

        if ($config['mcp_server']) {
            $services->set(AgentWatch::class)
                ->args([
                    service(McpAgents::class),
                    service('request_stack'),
                    $clock,
                    null === $config['mcp_agents']['agent'] ? inline_service(TokenCallAgent::class)->args([service('security.token_storage')->nullOnInvalid()]) : service($config['mcp_agents']['agent']),
                    null === $config['mcp_agents']['alerts'] ? service(McpAgentAlerts::class)->nullOnInvalid() : service($config['mcp_agents']['alerts']),
                    $config['mcp_agents']['days'],
                    service('logger')->nullOnInvalid(),
                ])
                ->tag('monolog.logger', ['channel' => 'synapse']);
        }

        $services->set(FormattedBench::class)
            ->args([service(Gateway::class), service(CallLog::class), service(SettingsStore::class), tagged_iterator(self::TRIAL_CALL_TAG), $clock, service(Brief::class)]);
    }

    /**
     * La mémoire à faits et la mémoire où l'on cherche : les sortes de preuves, l'endroit des faits,
     * la mémoire simple posée dessus, la révision par le modèle, les morceaux, la recherche, et son
     * outil quand l'application l'offre.
     *
     * @param array{purposes: string, common_tools: list<string>, facts: array{store: string, evidence_kinds: array<string, array{rank: string, source: bool, label: ?string}>, resolver: ?string, revision: array{retained: int, changes: int, merged: int}}, memory: array{chunks: string, table: string, text_search: string, dimensions: int, purpose: ?string, embeddings: ?string, search_share: float, sources: ?string, favoured: ?string, timezone: string}} $config
     */
    private function loadMemory(array $config, ServicesConfigurator $services, ReferenceConfigurator $clock): void
    {
        $facts = $config['facts'];
        $memory = $config['memory'];

        try {
            EvidenceKinds::declared($facts['evidence_kinds']);
            new \DateTimeZone($memory['timezone']);
        } catch (\Exception $fault) {
            throw new InvalidConfigurationException('La mémoire de synapse est mal déclarée : '.$fault->getMessage(), previous: $fault);
        }

        $fault = self::embeddingPurposeFault($config['purposes'], $memory['purpose']);

        if (!PostgresMemoryChunks::isName($memory['table']) || !PostgresMemoryChunks::isName($memory['text_search'])) {
            $fault = 'synapse.memory.table et synapse.memory.text_search s\'écrivent en lettres minuscules, chiffres et « _ ».';
        }

        if ($memory['search_share'] < 0.0 || $memory['search_share'] > 1.0) {
            $fault = \sprintf('synapse.memory.search_share est la part des plafonds du jour gardée aux recherches, entre 0 et 1 : %s n\'en est pas une.', $memory['search_share']);
        }

        if (null !== $fault) {
            throw new InvalidConfigurationException($fault);
        }

        $services->set(EvidenceKinds::class)
            ->factory([EvidenceKinds::class, 'declared'])
            ->args([$facts['evidence_kinds']]);
        $resolver = null === $facts['resolver'] ? service(EvidenceResolver::class)->nullOnInvalid() : service($facts['resolver']);

        $services->set('synapse.facts.doctrine', DoctrineFacts::class)
            ->args([service('doctrine.dbal.default_connection'), service(EvidenceKinds::class)]);
        $services->alias(Facts::class, $facts['store']);

        $services->set('synapse.memories.facts', FactMemories::class)
            ->args([
                service(Facts::class),
                $resolver,
                inline_service(\Closure::class)->factory([\Closure::class, 'fromCallable'])->args([[$clock, 'now']]),
            ]);
        $services->alias(FactMemories::class, 'synapse.memories.facts');
        $services->alias('synapse.memories.doctrine', 'synapse.memories.facts');

        $services->set(AccountEraser::class)
            ->public()
            ->args([
                service('doctrine.dbal.default_connection'),
                service(Conversations::class),
                service(MemoryChunks::class),
                service(ServerConnections::class)->nullOnInvalid(),
                service('event_dispatcher')->nullOnInvalid(),
                service('synapse.facts.doctrine'),
                $resolver,
            ]);

        $services->set(RevisionBounds::class)
            ->args([$facts['revision']['retained'], $facts['revision']['changes'], $facts['revision']['merged']]);
        $services->set(FactRevision::class)
            ->args([service(Facts::class), service(EvidenceKinds::class), $clock, $resolver, service(GestureQuota::class), service(RevisionBounds::class)]);
        $services->set(FactUpkeep::class)
            ->args([service(Facts::class)]);
        $services->set(FactChunks::class)
            ->args([$memory['timezone']]);

        $services->set('synapse.memory_chunks.postgres', PostgresMemoryChunks::class)
            ->args([service('doctrine.dbal.default_connection'), $memory['table'], $memory['text_search']]);
        $services->alias(MemoryChunks::class, $memory['chunks']);
        $services->set('synapse.memory_sources.facts', FactSources::class);
        $services->alias(MemorySources::class, $memory['sources'] ?? 'synapse.memory_sources.facts');

        // Les empreintes : le service de l'application, sinon la porte sous l'usage des empreintes,
        // sinon rien (par les mots seuls). L'alias se remplace dans les tests de l'application ;
        // celui de la porte reste nommé, pour qu'un service de l'application puisse s'y appuyer.
        if (null !== $memory['purpose']) {
            $services->set('synapse.memory_embeddings.gateway', GatewayMemoryEmbeddings::class)
                ->args([
                    service(Gateway::class),
                    inline_service($config['purposes'])->factory([$config['purposes'], 'from'])->args([$memory['purpose']]),
                    $memory['dimensions'],
                    service('synapse.ceilings'),
                    $memory['search_share'],
                    service(Origins::class),
                ]);
        }

        $chosen = $memory['embeddings'] ?? (null === $memory['purpose'] ? null : 'synapse.memory_embeddings.gateway');

        if (null !== $chosen) {
            $services->alias(MemoryEmbeddings::class, $chosen);
        }

        // Choisies, elles doivent exister ; sinon, une application peut encore en déclarer.
        $embeddings = null === $chosen ? service(MemoryEmbeddings::class)->nullOnInvalid() : service(MemoryEmbeddings::class);

        $services->set(MemoryIndex::class)
            ->args([service(MemoryChunks::class), $embeddings, $memory['dimensions'], service('logger')->nullOnInvalid()])
            ->tag('monolog.logger', ['channel' => 'synapse']);
        $services->set(MemorySearch::class)
            ->args([
                service(MemoryChunks::class),
                service(MemorySources::class),
                service(Facts::class),
                $clock,
                $embeddings,
                $memory['dimensions'],
                $resolver,
                $memory['favoured'],
                service('logger')->nullOnInvalid(),
                service(FactChunks::class),
            ])
            ->tag('monolog.logger', ['channel' => 'synapse']);

        if (\in_array(SearchMemoryTool::NAME, $config['common_tools'], true)) {
            $services->set('synapse.tool.search_memory', SearchMemoryTool::class)
                ->args([service(MemorySearch::class), service(MemorySources::class), service(RunScope::class), $memory['timezone']])
                ->tag(self::TOOL_TAG);
        }

        $services->set('synapse.command.memories_to_facts', MemoriesToFactsCommand::class)
            ->args([service('doctrine.dbal.default_connection'), service(Facts::class), service('synapse.memories.facts')])
            ->tag('console.command');
    }

    /**
     * Les tâches : le livre des tâches déclarées, l'endroit des tâches posées par l'assistant, son
     * outil quand l'application l'offre, et la commande qui passe ce qui est dû.
     *
     * @param array{purposes: string, common_tools: list<string>, tasks: array{timezone: ?string, per_day: int, active: int, shortest_interval: int, purpose: ?string, instructions: string, store: string, passes: string}} $config
     */
    private function loadTasks(array $config, ServicesConfigurator $services, ReferenceConfigurator $clock): void
    {
        $tasks = $config['tasks'];
        $services->set('synapse.tasks.timezone', \DateTimeZone::class)->args([$tasks['timezone'] ?? date_default_timezone_get()]);
        $zone = service('synapse.tasks.timezone');

        $services->set(Timing::class)->args([$zone]);
        $services->set(TaskBook::class)
            ->public()
            ->args([tagged_iterator(self::TASK_LIST_TAG), tagged_iterator(self::TASK_RUNNER_TAG), tagged_iterator(self::TASK_SHOWCASE_TAG), $config['purposes']]);

        $services->set('synapse.scheduled_tasks.doctrine', DoctrineScheduledTasks::class)
            ->args([service('doctrine.dbal.default_connection')]);
        $services->alias(ScheduledTasks::class, $tasks['store']);
        $services->set('synapse.task_passes.doctrine', DoctrineTaskPasses::class)
            ->args([service('doctrine.dbal.default_connection')]);
        $services->alias(TaskPasses::class, $tasks['passes']);

        if (\in_array(ScheduleTaskTool::NAME, $config['common_tools'], true)) {
            $services->set('synapse.tool.schedule_task', ScheduleTaskTool::class)
                ->args([service(ScheduledTasks::class), service(RunScope::class), $clock, $zone, $tasks['per_day'], $tasks['active'], $tasks['shortest_interval'], $tasks['purpose']])
                ->tag(self::TOOL_TAG);
        }

        $services->set(DueTasks::class)
            ->args([
                service(ScheduledTasks::class),
                service(TaskPasses::class),
                service(TaskBook::class),
                service(Assistant::class),
                service(Chat::class),
                service(Conversations::class),
                service(Initiatives::class),
                $clock,
                service(Timing::class),
                $config['purposes'],
                $tasks['purpose'],
                $tasks['instructions'],
                tagged_iterator(self::TASK_DELIVERY_TAG),
                service('logger')->nullOnInvalid(),
                service(ActsForAccount::class)->nullOnInvalid(),
            ])
            ->arg('$brief', service(Brief::class))
            ->tag('monolog.logger', ['channel' => 'synapse']);

        $services->set(WorkStep::class)
            ->public()
            ->args([
                service(Assistant::class),
                service(Gateway::class),
                service('synapse.ceilings'),
                service(SettingsStore::class),
                $clock,
                service(Timing::class),
                service(OutputGuard::class),
                service(ActsForAccount::class)->nullOnInvalid(),
            ])
            ->arg('$brief', service(Brief::class));

        $services->set('synapse.planned.tasks', PlannedTasks::class)
            ->args([service(ScheduledTasks::class)])
            ->tag(self::PLANNED_TAG);
        $services->set('synapse.planned.words', PlannedWords::class)
            ->args([service(KeptWords::class), service(Features::class)])
            ->tag(self::PLANNED_TAG);
        $services->set(Upcoming::class)
            ->public()
            ->args([tagged_iterator(self::PLANNED_TAG), $clock]);

        $services->set('synapse.command.tasks_run', RunTasksCommand::class)
            ->args([service(DueTasks::class), '%kernel.cache_dir%/synapse_tasks.lock'])
            ->tag('console.command');
    }

    /**
     * @param array{project_id?: string, keys?: string, http_client: string} $vertex
     */
    private function loadVertex(array $vertex, ServicesConfigurator $services, ReferenceConfigurator $clock, bool $tracing): void
    {
        if (!class_exists(\Symfony\AI\Platform\Bridge\VertexAi\Factory::class) || !class_exists(\Google\Auth\ApplicationDefaultCredentials::class)) {
            throw new InvalidConfigurationException('synapse.vertex demande les paquets symfony/ai-vertex-ai-platform et google/auth.');
        }

        $inner = service($vertex['http_client']);

        if ($tracing) {
            $services->set('synapse.vertex.traced_client', TracingHttpClient::class)
                ->args([$inner, service(Tracer::class)]);
            $inner = service('synapse.vertex.traced_client');
        }

        if (isset($vertex['keys'])) {
            $services->set(self::VERTEX_PLATFORM, KeyedVertexPlatforms::class)
                ->args([service($vertex['keys']), self::VERTEX_PLATFORM, $vertex['project_id'] ?? null, $inner, $clock, service(CallPatience::class), service('event_dispatcher')->nullOnInvalid()]);

            return;
        }

        $services->set('synapse.vertex.credentials', \Google\Auth\FetchAuthTokenInterface::class)
            ->lazy(\Google\Auth\FetchAuthTokenInterface::class)
            ->factory([\Google\Auth\ApplicationDefaultCredentials::class, 'getCredentials'])
            ->args(['https://www.googleapis.com/auth/cloud-platform']);

        $services->set('synapse.vertex.http_client', GoogleTokenHttpClient::class)
            ->args([$inner, service('synapse.vertex.credentials'), $clock, service(CallPatience::class)]);

        $services->set(self::VERTEX_PLATFORM, VertexPlatforms::class)
            ->args([$vertex['project_id'] ?? '', service('synapse.vertex.http_client'), service('event_dispatcher')->nullOnInvalid()]);
    }

    /**
     * @param array{api_key?: string, keys?: string, http_client: string} $ovh
     */
    private function loadOvh(#[\SensitiveParameter] array $ovh, ServicesConfigurator $services, bool $tracing): void
    {
        if (!class_exists(\Symfony\AI\Platform\Bridge\Generic\Factory::class)) {
            throw new InvalidConfigurationException('synapse.ovh demande le paquet symfony/ai-generic-platform.');
        }

        $client = service($ovh['http_client']);

        if ($tracing) {
            $services->set('synapse.ovh.traced_client', TracingHttpClient::class)
                ->args([$client, service(Tracer::class)]);
            $client = service('synapse.ovh.traced_client');
        }

        if (isset($ovh['keys'])) {
            $services->set(self::OVH_PLATFORM, KeyedOvhPlatform::class)
                ->args([service($ovh['keys']), self::OVH_PLATFORM, $client, service('event_dispatcher')->nullOnInvalid()]);

            return;
        }

        $services->set(self::OVH_PLATFORM, OvhPlatform::class)
            ->args([$ovh['api_key'] ?? '', $client, service('event_dispatcher')->nullOnInvalid()]);
    }

    /**
     * @param array{purposes: string, tool_access: string, tool_permissions: array<string, string>, tool_places: array<string, list<string>>, missing_reports: string, referenced_files: ?string, memories: string, mcp_calls: string, conversations: string, conversation_cipher: string|null, held_answers: array{store: string, hours: int}, answer_queue: ?string, chat: array{setup: ?string, layout: string, while_answering: bool, files: array{max_bytes: int, types: list<string>}, api: array{speak: bool}}, summary_purpose: ?string, title_purpose: ?string, output: array{hosts: list<string>}, safeguards: string, mcp_instructions: string, mcp_server: bool, mcp_clients: array<string, array{url: string, title: ?string, prefix: ?string, permission: string, places: list<string>, contacts: bool, timeout: float, list_for: int, max_bytes: int}>, mcp_credentials: ?string, added_servers: array{enabled: bool, permission: ?string, places: list<string>, internal: list<string>, per_person: int, application: string, contacts: bool, timeout: float, max_bytes: int, list_for: int, seal: ?string, store: string, http_client: string}, common_tools: list<string>, guides: ?string, image_purpose: ?string, research_purpose: ?string, code_sandbox: ?string, browser: ?string, browsing_purpose: ?string, working_hours: array{timezone: string, days: list<int>, from: string, to: string}} $config
     */
    private function loadAgent(array $config, ServicesConfigurator $services, ReferenceConfigurator $clock, ContainerBuilder $builder): void
    {
        $servers = self::remoteServers($config['mcp_clients'], $config['tool_places'], static fn (string $value): bool => $builder->resolveEnvPlaceholders($value, '%%env(%s)%%') === $value);
        $added = $config['added_servers'];

        if ($added['enabled']) {
            self::refuseAddedServers($added, $config['tool_places'], $servers);
        }

        $services->set('synapse.tool_access.permission', PermissionToolAccess::class)
            ->args([
                service('security.authorization_checker')->nullOnInvalid(),
                $config['tool_permissions'],
                service('security.user_providers')->nullOnInvalid(),
                array_combine(array_map(static fn (RemoteServer $server): string => $server->prefix, $servers), array_map(static fn (string $name): string => $config['mcp_clients'][$name]['permission'], array_keys($servers))) + ($added['enabled'] ? [AddedServer::PREFIX => (string) $added['permission']] : []),
            ]);
        $services->alias(ToolAccess::class, $config['tool_access']);
        $services->set(ToolPlaces::class)->args([$config['tool_places'], array_map(static fn (array $client): array => $client['places'], $config['mcp_clients']) + ($added['enabled'] ? [ToolPlaces::ADDED => $added['places']] : [])]);

        $services->set('synapse.missing_reports.doctrine', DoctrineMissingReports::class)
            ->args([service('doctrine.dbal.default_connection')]);
        $services->alias(MissingReports::class, $config['missing_reports']);

        $services->set('synapse.mcp_calls.doctrine', DoctrineMcpCalls::class)
            ->args([service('doctrine.dbal.default_connection')]);
        $services->alias(McpCalls::class, $config['mcp_calls']);

        $services->set(RunScope::class);

        $services->set(UseApplicationToolFactoryPass::FACTORY, ReflectionToolFactory::class);
        $services->set('synapse.toolbox', Toolbox::class)
            ->args([tagged_iterator(self::TOOL_TAG), service(UseApplicationToolFactoryPass::FACTORY)]);
        $services->set('synapse.toolbox.local', Toolbox::class)
            ->args([tagged_iterator(self::TOOL_TAG), service(UseApplicationToolFactoryPass::FACTORY)]);

        if ([] !== $servers) {
            if (!interface_exists(HttpClientInterface::class)) {
                throw new InvalidConfigurationException('synapse.mcp_clients demande le paquet symfony/http-client.');
            }

            $services->set('synapse.mcp_client', McpHttpClient::class)
                ->args([service('http_client')]);
            $services->set('synapse.toolbox.remote', RemoteMcpToolbox::class)
                ->decorate('synapse.toolbox', null, 10)
                ->args([
                    service('.inner'),
                    service('synapse.mcp_client'),
                    array_values(array_map(static fn (RemoteServer $server) => inline_service(RemoteServer::class)->args([$server->name, $server->url, $server->title, $server->prefix, $server->contacts, $server->timeout, $server->listFor, null, $server->most]), $servers)),
                    null === $config['mcp_credentials'] ? service(McpServerCredentials::class)->nullOnInvalid() : service($config['mcp_credentials']),
                    service(RunScope::class),
                    service(McpCalls::class),
                    $clock,
                    service('logger')->nullOnInvalid(),
                    service('cache.app')->nullOnInvalid(),
                ])
                ->tag('monolog.logger', ['channel' => 'synapse']);
            $services->set(RemoteTools::class)
                ->public()
                ->args([
                    service('synapse.toolbox.remote'),
                    service(ToolAccess::class),
                    service(RunScope::class),
                    service(Features::class),
                    service(ToolChoices::class),
                    service(ActingAccount::class)->nullOnInvalid(),
                ]);
        }

        if ($added['enabled']) {
            $this->loadAddedServers($added, $services, $clock);
        }

        if (\in_array(DelegateTool::NAME, $config['common_tools'], true)) {
            $services->set('synapse.toolbox.helpers', HelpersToolbox::class)
                ->decorate('synapse.toolbox')
                ->args([service('.inner'), tagged_iterator(self::HELPER_TAG), DelegateTool::NAME]);
            $services->set('synapse.tool.delegate', DelegateTool::class)
                ->args([service_closure(Assistant::class), tagged_iterator(self::HELPER_TAG), service(RunScope::class)])
                ->arg('$brief', service(Brief::class))
                ->tag(self::TOOL_TAG);
        }

        $services->set(GatewayPlatform::class)->args([service(Gateway::class)]);

        $services->set('synapse.link_check', RouterLinkCheck::class)
            ->args([service('router')]);
        $services->set(OutputGuard::class)
            ->args([service('synapse.link_check')->nullOnInvalid(), $config['output']['hosts']]);

        $services->set(Assistant::class)
            ->args([
                service(Gateway::class),
                service('synapse.toolbox'),
                service(ToolAccess::class),
                service(SettingsStore::class),
                service(CallLog::class),
                service(RunScope::class),
                service('logger')->nullOnInvalid(),
                service(Features::class),
                service(OutputGuard::class),
                service(FoundSources::class),
                service(GestureQuota::class),
                service(Approvals::class)->nullOnInvalid(),
                service(ToolChoices::class),
            ])
            ->arg('$brief', service(Brief::class))
            ->arg('$protections', service(Protections::class))
            ->tag('monolog.logger', ['channel' => 'synapse']);
        $services->set(ToolConsents::class)
            ->args([
                service('synapse.toolbox'),
                service(ToolAccess::class),
                service(ToolChoices::class),
                $clock,
                service(Features::class),
                service(RunScope::class),
            ]);

        $offered = array_flip($config['common_tools']);

        if (isset($offered['ask_person'])) {
            $services->set('synapse.tool.ask_person', AskPersonTool::class)->tag(self::TOOL_TAG);
        }

        if (isset($offered[RememberTool::NAME])) {
            $services->alias(Memories::class, $config['memories']);
            $services->set('synapse.tool.remember', RememberTool::class)
                ->args([service(Memories::class), service(RunScope::class), $clock])
                ->tag(self::TOOL_TAG);
        }

        if (isset($offered['report_missing'])) {
            $services->set('synapse.tool.report_missing', ReportMissingTool::class)
                ->args([service(MissingReports::class), service(RunScope::class), $clock])
                ->tag(self::TOOL_TAG);
        }

        if (isset($offered['read_guide']) && null !== $config['guides']) {
            $services->set('synapse.guides', GuideBook::class)->args([$config['guides'], service(ServerWording::class)->nullOnInvalid()]);
            $services->set('synapse.tool.read_guide', ReadGuideTool::class)
                ->args([service('synapse.guides')])
                ->tag(self::TOOL_TAG);
            $services->set('synapse.command.guide_skill', GuideSkillCommand::class)
                ->args([
                    inline_service(\Closure::class)->factory([\Closure::class, 'fromCallable'])->args([[service('synapse.guides'), 'index']]),
                    inline_service(\Closure::class)->factory([\Closure::class, 'fromCallable'])->args([[service('synapse.guides'), 'read']]),
                    $config['mcp_instructions'],
                ])
                ->tag('console.command');
        }

        if (isset($offered['find_free_slots'])) {
            $hours = $config['working_hours'];
            $services->set('synapse.working_hours', WorkingHours::class)
                ->args([inline_service(\DateTimeZone::class)->args([$hours['timezone']]), $hours['days'], $hours['from'], $hours['to']]);
            $services->set('synapse.tool.find_free_slots', FindFreeSlotsTool::class)
                ->args([service(BusyTimes::class), service('synapse.working_hours'), $clock])
                ->tag(self::TOOL_TAG);
        }

        if (isset($offered['search_web']) && null !== $config['research_purpose']) {
            $services->set('synapse.tool.search_web', SearchWebTool::class)
                ->args([
                    service(WebResearch::class),
                    inline_service($config['purposes'])->factory([$config['purposes'], 'from'])->args([$config['research_purpose']]),
                    service(RunScope::class),
                    service('logger')->nullOnInvalid(),
                    service(Protections::class),
                ])
                ->tag(self::TOOL_TAG)
                ->tag('monolog.logger', ['channel' => 'synapse']);
            $services->set('synapse.toolbox.search_wording', SearchWordingToolbox::class)
                ->decorate('synapse.toolbox')
                ->args([service('.inner'), service(Protections::class)]);
        }

        if (isset($offered['generate_image']) && null !== $config['image_purpose']) {
            $services->set('synapse.tool.generate_image', GenerateImageTool::class)
                ->args([
                    service(Gateway::class),
                    inline_service($config['purposes'])->factory([$config['purposes'], 'from'])->args([$config['image_purpose']]),
                    service(ImageStore::class),
                    service(RunScope::class),
                    service('logger')->nullOnInvalid(),
                ])
                ->arg('$brief', service(Brief::class))
                ->tag(self::TOOL_TAG)
                ->tag('monolog.logger', ['channel' => 'synapse']);
        }

        if (null !== $config['conversation_cipher'] && 'synapse.conversations.doctrine' !== $config['conversations']) {
            throw new InvalidConfigurationException('synapse.conversation_cipher ne chiffre que les tables du paquet : le service nommé sous synapse.conversations range les fils ailleurs, et les chiffre lui-même.');
        }

        $services->set('synapse.conversation_vault', ConversationVault::class)
            ->args([null === $config['conversation_cipher'] ? null : service($config['conversation_cipher']), service('logger')->nullOnInvalid()])
            ->tag('monolog.logger', ['channel' => 'synapse']);
        $services->set('synapse.conversations.doctrine', DoctrineConversations::class)
            ->args([service('doctrine.dbal.default_connection'), service('synapse.conversation_vault')]);
        $services->alias(Conversations::class, $config['conversations']);

        if (null !== $config['conversation_cipher']) {
            $services->set('synapse.command.conversations_encrypt', EncryptConversationsCommand::class)
                ->args([service('synapse.conversations.doctrine'), 'synapse.held_answers.doctrine' === $config['held_answers']['store'] ? service('synapse.held_answers.doctrine') : null])
                ->tag('console.command');
        }

        if ('synapse.conversations.doctrine' === $config['conversations']) {
            $services->set('synapse.command.conversations_reindex', ReindexConversationsCommand::class)
                ->args([service('synapse.conversations.doctrine')])
                ->tag('console.command');
        }

        if (isset($offered['read_attachment'])) {
            $services->set('synapse.tool.read_attachment', ReadAttachmentTool::class)
                ->args([service(Conversations::class), service(RunScope::class), null === $config['referenced_files'] ? null : service($config['referenced_files'])])
                ->tag(self::TOOL_TAG);
        }

        if (isset($offered[CodeSandbox::TOOL])) {
            $services->set(CodeSandbox::class)->args([$config['code_sandbox']]);
            $services->set('synapse.tool.run_code', RunCodeTool::class)
                ->args([service(CodeSandbox::class), service(Conversations::class), service(RunScope::class), null === $config['referenced_files'] ? null : service($config['referenced_files'])])
                ->tag(self::TOOL_TAG);
            $services->set('synapse.toolbox.code_sandbox', CodeSandboxToolbox::class)
                ->decorate('synapse.toolbox')
                ->args([service('.inner'), service(CodeSandbox::class)]);
        }

        if (isset($offered[WebBrowser::TOOL]) && null !== $config['browsing_purpose']) {
            $services->set(WebBrowser::class)->args([$config['browser']]);
            $services->set(PageReader::class)
                ->args([
                    service(WebBrowser::class),
                    service(Gateway::class),
                    service(SettingsStore::class),
                    service(CallLog::class),
                    service(RunScope::class),
                    $clock,
                    service('synapse.tasks.timezone'),
                    service(PrivateNames::class)->nullOnInvalid(),
                    service(ActingAccount::class)->nullOnInvalid(),
                    service(Brief::class),
                    service(Protections::class),
                    service('logger')->nullOnInvalid(),
                ])
                ->tag('monolog.logger', ['channel' => 'synapse']);
            $services->set('synapse.tool.browse_web', BrowseWebTool::class)
                ->args([
                    service(PageReader::class),
                    inline_service($config['purposes'])->factory([$config['purposes'], 'from'])->args([$config['browsing_purpose']]),
                    service(Conversations::class),
                    service(FoundSources::class),
                    service(RunScope::class),
                    service('logger')->nullOnInvalid(),
                ])
                ->tag(self::TOOL_TAG)
                ->tag('monolog.logger', ['channel' => 'synapse']);
            $services->set('synapse.toolbox.browser', BrowserToolbox::class)
                ->decorate('synapse.toolbox')
                ->args([service('.inner'), service(WebBrowser::class), service(Protections::class)]);
        }

        if (null !== $config['summary_purpose']) {
            $services->set('synapse.summarizer', Summarizer::class)
                ->args([
                    service(Gateway::class),
                    inline_service($config['purposes'])->factory([$config['purposes'], 'from'])->args([$config['summary_purpose']]),
                    service('logger')->nullOnInvalid(),
                ])
                ->arg('$brief', service(Brief::class))
                ->tag('monolog.logger', ['channel' => 'synapse']);
        }

        if (null !== $config['title_purpose']) {
            $services->set('synapse.titler', Titler::class)
                ->args([
                    service(Gateway::class),
                    inline_service($config['purposes'])->factory([$config['purposes'], 'from'])->args([$config['title_purpose']]),
                    service(Brief::class),
                ])
                ->lazy();
            // La réponse est partie quand la page ou la commande se termine, et, dans un worker, quand il
            // passe au message suivant : celui-ci est alors acquitté, et ne revient pas si le worker s'arrête.
            $services->set(ThreadTitles::class)
                ->args([service(Conversations::class), service('synapse.titler'), service(Origins::class), service('logger')->nullOnInvalid()])
                ->tag('kernel.event_listener', ['event' => 'kernel.terminate', 'method' => 'flush'])
                ->tag('kernel.event_listener', ['event' => 'console.terminate', 'method' => 'flush'])
                ->tag('kernel.event_listener', ['event' => WorkerRunningEvent::class, 'method' => 'flush'])
                ->tag('kernel.reset', ['method' => 'reset'])
                ->tag('monolog.logger', ['channel' => 'synapse']);
        }

        $services->set(Pulse::class)->tag('kernel.reset', ['method' => 'reset']);

        if ($config['chat']['while_answering'] && null === $config['answer_queue']) {
            throw new InvalidConfigurationException('synapse.chat.while_answering demande une file pour les réponses : réglez synapse.answer_queue.');
        }

        $services->set(Chat::class)
            ->args([
                service(Assistant::class),
                service(Conversations::class),
                $clock,
                $config['purposes'],
                null === $config['summary_purpose'] ? null : service('synapse.summarizer'),
                \in_array(RememberTool::NAME, $config['common_tools'], true) ? service(Memories::class) : null,
                service(Features::class),
                null === $config['referenced_files'] ? null : service($config['referenced_files']),
                null === $config['answer_queue'] ? null : service(AnswerQueue::class),
                service(ChatPreparation::class)->nullOnInvalid(),
                service('event_dispatcher')->nullOnInvalid(),
                $config['chat']['while_answering'],
            ])
            ->arg('$brief', service(Brief::class))
            ->arg('$stops', service(StopRequests::class))
            ->arg('$titles', null === $config['title_purpose'] ? null : service(ThreadTitles::class));

        $services->set(ChatFiles::class)
            ->args([service(FileReading::class)->nullOnInvalid(), $config['chat']['files']['max_bytes'], $config['chat']['files']['types']]);

        if (null !== $config['answer_queue']) {
            $this->loadAnswerQueue($config['answer_queue'], $services);
        }

        if ($config['mcp_server']) {
            if (!interface_exists(LoaderInterface::class)) {
                throw new InvalidConfigurationException('synapse.mcp_server demande le paquet symfony/mcp-bundle.');
            }

            $services->set('synapse.mcp.loader', ToolboxMcpLoader::class)
                ->args([
                    service('synapse.toolbox'),
                    service(ToolAccess::class),
                    service(ToolPlaces::class),
                    service(McpCalls::class),
                    $clock,
                    service('security.token_storage')->nullOnInvalid(),
                    service('logger')->nullOnInvalid(),
                    service(SettingsStore::class),
                    service(Features::class),
                    service(McpCallAccount::class)->nullOnInvalid(),
                    service(Authorship::class),
                    service(AgentWatch::class),
                    service(GestureQuota::class),
                ])
                ->tag('mcp.loader');

            $services->set(ServerInstructions::class)
                ->public()
                ->args([
                    $config['mcp_instructions'],
                    $config['safeguards'],
                    isset($offered['read_guide']) && null !== $config['guides'] ? inline_service(\Closure::class)->factory([\Closure::class, 'fromCallable'])->args([[service('synapse.guides'), 'index']]) : null,
                    service(ServerWording::class)->nullOnInvalid(),
                    service(Protections::class),
                ]);
        }
    }

    /**
     * Le serveur OAuth du serveur MCP : la découverte, l'inscription, l'accord et le jeton.
     *
     * @param array{application: string, callbacks: list<non-empty-string>, scopes: list<non-empty-string>, resource_route: string, registrations_per_hour: int, user_provider: string} $oauth
     */
    private function loadOauth(array $oauth, string $layout, ServicesConfigurator $services): void
    {
        if (!class_exists(AuthorizationRequestResolveEvent::class)) {
            throw new InvalidConfigurationException('synapse.mcp_oauth demande le paquet league/oauth2-server-bundle.');
        }

        if (!class_exists(RateLimiterFactory::class)) {
            throw new InvalidConfigurationException('synapse.mcp_oauth demande le paquet symfony/rate-limiter, qui freine les inscriptions.');
        }

        $services->set(ConnectorCallbacks::class)->args([$oauth['callbacks']]);

        $services->set(MetadataController::class)
            ->public()
            ->args([service('router'), $oauth['scopes'], $oauth['resource_route']]);

        $services->set('synapse.oauth.registration_limiter', RateLimiterFactory::class)
            ->args([
                ['id' => 'synapse_oauth_registration', 'policy' => 'sliding_window', 'limit' => $oauth['registrations_per_hour'], 'interval' => '1 hour'],
                inline_service(CacheStorage::class)->args([service('cache.app')]),
            ]);

        $services->set(RegistrationController::class)
            ->public()
            ->args([
                service(ClientManagerInterface::class),
                service('league.oauth2_server.password_hasher'),
                service('synapse.oauth.registration_limiter'),
                service(ConnectorCallbacks::class),
                $oauth['scopes'],
            ]);

        $services->set(ConsentListener::class)
            ->args([
                service('request_stack'),
                service('security.csrf.token_manager'),
                service('twig'),
                service(ConnectorCallbacks::class),
                $oauth['application'],
                $layout,
            ])
            ->tag('kernel.event_listener', ['event' => OAuth2Events::AUTHORIZATION_REQUEST_RESOLVE]);

        $services->set(TokenAuthenticator::class)
            ->args([
                service(ResourceServer::class),
                service($oauth['user_provider']),
                inline_service(Psr17Factory::class),
                service('router'),
                $oauth['scopes'],
                $oauth['application'],
                $oauth['resource_route'],
                service('logger')->nullOnInvalid(),
            ]);
    }

    /**
     * La file des réponses de la discussion : celle du paquet sur Symfony Messenger, avec ce qui la
     * reçoit dans le worker, ou celle de l'application.
     */
    private function loadAnswerQueue(string $queue, ServicesConfigurator $services): void
    {
        if ('messenger' !== $queue) {
            $services->alias(AnswerQueue::class, $queue);

            return;
        }

        if (!interface_exists(MessageBusInterface::class)) {
            throw new InvalidConfigurationException('synapse.answer_queue: messenger demande le paquet symfony/messenger.');
        }

        $services->set(MessengerAnswerQueue::class)->args([service(MessageBusInterface::class)]);
        $services->alias(AnswerQueue::class, MessengerAnswerQueue::class);
        $services->set(AnswerInBackgroundHandler::class)
            ->args([service(Chat::class), service('logger')->nullOnInvalid()])
            ->tag('messenger.message_handler')
            ->tag('monolog.logger', ['channel' => 'synapse']);
    }

    /**
     * La fenêtre de discussion, quand l'application a dit qui parle et de quoi.
     *
     * @param array{setup: ?string, layout: string, while_answering: bool, files: array{max_bytes: int, types: list<string>}, api: array{speak: bool}} $chat
     * @param string|null                                                                                                                              $adminRole       le rôle qui ouvre les pages de suivi
     * @param bool                                                                                                                                     $memory          vrai quand l'application offre la mémoire
     * @param string|null                                                                                                                              $referencedFiles le service qui laisse citer les fichiers de l'application
     * @param bool                                                                                                                                     $scheduling      vrai quand l'assistant peut poser des tâches
     */
    private function loadChat(array $chat, ?string $adminRole, bool $memory, ?string $referencedFiles, ServicesConfigurator $services, bool $scheduling = false): void
    {
        if (null === $chat['setup']) {
            return;
        }

        $missing = array_keys(array_filter([
            'symfony/twig-bundle' => !class_exists(Environment::class),
            'symfony/security-csrf' => !interface_exists(CsrfTokenManagerInterface::class),
            'symfony/routing' => !interface_exists(UrlGeneratorInterface::class),
            'league/commonmark' => !class_exists(MarkdownConverter::class),
        ]));

        if ([] !== $missing) {
            throw new InvalidConfigurationException(\sprintf('synapse.chat.setup demande la fenêtre de discussion, qui a besoin de %s : composer require %s', implode(', ', $missing), implode(' ', $missing)));
        }

        $services->alias(ChatSetup::class, $chat['setup']);
        $services->set(Markdown::class);
        $services->set(ChatScreen::class)
            ->args([service(Chat::class), service(ChatSetup::class), service(Markdown::class), service(ChatOpenings::class)->nullOnInvalid(), service(Features::class), service(SettingsStore::class), service(Speaker::class)->nullOnInvalid(), null === $referencedFiles ? null : service($referencedFiles), service(ChatFiles::class)]);
        $services->set(ChatExtension::class)
            ->args([service(ChatScreen::class), service('security.csrf.token_manager'), service('router'), $adminRole, service('security.authorization_checker')->nullOnInvalid()])
            ->tag('twig.extension');
        $services->set(ChatController::class)
            ->public()
            ->args([
                service(Chat::class),
                service(ChatScreen::class),
                service(ChatSetup::class),
                service('twig'),
                service('security.csrf.token_manager'),
                service('router'),
                $chat['layout'],
                service(Pulse::class),
                service('logger')->nullOnInvalid(),
                service(Speaker::class)->nullOnInvalid(),
                service(Features::class),
                service(UseApplicationClockPass::CLOCK),
                service(ChatFiles::class),
            ])
            ->tag('controller.service_arguments')
            ->tag('monolog.logger', ['channel' => 'synapse']);

        $services->set(ApiController::class)
            ->public()
            ->args([
                service(Chat::class),
                service(ChatScreen::class),
                service(ChatSetup::class),
                service(ChatController::class),
                service('router'),
                service(Pulse::class),
                service('logger')->nullOnInvalid(),
                service(Speaker::class)->nullOnInvalid(),
                service(Features::class),
                service(ChatFiles::class),
                $chat['api']['speak'],
                service(ShownData::class)->nullOnInvalid(),
            ])
            ->tag('controller.service_arguments')
            ->tag('monolog.logger', ['channel' => 'synapse']);

        $services->set(MemoryController::class)
            ->public()
            ->args([
                service(Memories::class)->nullOnInvalid(),
                service(Features::class),
                service(ChatSetup::class),
                service(UseApplicationClockPass::CLOCK),
                service('twig'),
                service('security.csrf.token_manager'),
                service('router'),
                $chat['layout'],
            ])
            ->tag('controller.service_arguments');
        $services->set(FeaturesController::class)
            ->public()
            ->args([
                service(Features::class),
                service(FeatureChoices::class),
                service(ChatSetup::class),
                service(UseApplicationClockPass::CLOCK),
                service('twig'),
                service('security.csrf.token_manager'),
                service('router'),
                $chat['layout'],
            ])
            ->tag('controller.service_arguments');

        $services->set(InitiativesController::class)
            ->public()
            ->args([
                service(Initiatives::class),
                service(Features::class),
                service(ChatSetup::class),
                service('twig'),
                $chat['layout'],
                $scheduling ? service(ScheduledTasks::class) : null,
                service('security.csrf.token_manager'),
                service('router'),
                service(Timing::class),
                service(UseApplicationClockPass::CLOCK),
            ])
            ->tag('controller.service_arguments');

        $services->set(UsageController::class)
            ->public()
            ->args([
                service(CallLog::class),
                service(ChatSetup::class),
                service(UseApplicationClockPass::CLOCK),
                service('twig'),
                $chat['layout'],
                $memory,
                service(Features::class),
                service(PurposeNames::class),
                $scheduling,
                service(LimitCards::class),
            ])
            ->tag('controller.service_arguments');
    }

    /**
     * Les serveurs MCP que les personnes ajoutent : leur table, leurs clés scellées, leur client
     * gardé, et leurs outils dans la boîte de l'assistant.
     *
     * @param array{permission: ?string, places: list<string>, internal: list<string>, per_person: int, application: string, contacts: bool, timeout: float, max_bytes: int, list_for: int, seal: ?string, store: string, http_client: string} $added
     */
    private function loadAddedServers(array $added, ServicesConfigurator $services, ReferenceConfigurator $clock): void
    {
        $services->set('synapse.added_servers.doctrine', DoctrineAddedServers::class)
            ->args([service('doctrine.dbal.default_connection')]);
        $services->alias(AddedServers::class, $added['store']);
        $services->set('synapse.seal', SodiumSeal::class)->args(['%kernel.secret%']);
        $services->alias(SecretSeal::class, 'synapse.seal');
        $services->set('synapse.added_servers.http', HttpClientInterface::class)->factory([HttpClient::class, 'create']);
        $services->set('synapse.added_servers.guard', AddressGuard::class)->args([$added['internal']]);
        $services->set('synapse.added_servers.guarded_http', GuardedHttpClient::class)
            ->args([service($added['http_client']), service('synapse.added_servers.guard'), $added['max_bytes'], $added['timeout']]);
        $services->set('synapse.added_servers.oauth', OauthClient::class)
            ->args([service('synapse.added_servers.guarded_http'), service('synapse.added_servers.guard')]);
        $services->set('synapse.added_servers.client', McpHttpClient::class)
            ->args([service('synapse.added_servers.guarded_http')]);
        $services->set('synapse.added_servers.keys', AddedServerKeys::class)
            ->args([service(AddedServers::class), null === $added['seal'] ? service(SecretSeal::class) : service($added['seal']), service('synapse.added_servers.oauth'), $clock, $added['timeout'], $added['list_for'], $added['contacts']]);
        $services->set(ServerConnections::class)
            ->public()
            ->args([
                service(AddedServers::class),
                service('synapse.added_servers.keys'),
                service('synapse.added_servers.guard'),
                service('synapse.added_servers.client'),
                service('synapse.added_servers.oauth'),
                service(ToolChoices::class),
                $clock,
                $added['per_person'],
                $added['application'],
            ]);
        $services->set('synapse.toolbox.added', RemoteMcpToolbox::class)
            ->decorate('synapse.toolbox', null, 9)
            ->args([
                service('.inner'),
                service('synapse.added_servers.client'),
                service('synapse.added_servers.keys'),
                null,
                service(RunScope::class),
                service(McpCalls::class),
                $clock,
                service('logger')->nullOnInvalid(),
                service('cache.app')->nullOnInvalid(),
            ])
            ->tag('monolog.logger', ['channel' => 'synapse']);
    }

    /**
     * Les pages de suivi, quand l'application a de quoi les rendre ; sinon, un contrôleur qui dit
     * ce qui manque à qui les ouvre.
     *
     * @param array{layout: string, role: ?string, tabs: list<array{label: string, route: string}>} $admin
     * @param array<string, string>                                                                 $gestureNames
     * @param array<string, string>                                                                 $toolPermissions
     * @param bool                                                                                  $scheduling      vrai quand l'assistant peut poser des tâches
     * @param list<string>                                                                          $served          les usages que le paquet appelle de lui-même pendant une réponse
     * @param string|null                                                                           $scheduled       l'usage de tout ce que l'assistant programme
     */
    private function loadAdmin(array $admin, string $purposes, array $gestureNames, array $toolPermissions, ServicesConfigurator $services, ReferenceConfigurator $clock, bool $scheduling = false, array $served = [], ?string $scheduled = null): void
    {
        if (!class_exists(Environment::class) || !interface_exists(CsrfTokenManagerInterface::class) || !interface_exists(UrlGeneratorInterface::class)) {
            $services->set(AdminController::class)
                ->public()
                ->factory([AdminController::class, 'unwired']);

            return;
        }

        $services->set(AdminExtension::class)
            ->args([service(PurposeNames::class), $admin['layout'], $admin['tabs']])
            ->tag('twig.extension');
        $services->set(AdminScreen::class)
            ->args([
                service(CallLog::class),
                service(SettingsStore::class),
                service(SettingsEditor::class),
                service(MissingReports::class),
                $clock,
                $purposes,
                service(CallTraces::class),
                '%synapse.traces%',
                service('synapse.toolbox'),
                service(ToolAccess::class),
                $toolPermissions,
                service(McpCalls::class),
                service(ToolPlaces::class),
                service(Features::class),
                service(PurposeNames::class),
                service(ModelRests::class),
                service(GestureQuota::class),
                service(LimitCards::class),
                tagged_iterator(self::MCP_TOOLBOX_TAG),
                '%synapse.traces_days%',
                '%synapse.platforms%',
                service(Protections::class),
                '%synapse.platform_labels%',
                '%synapse.tool_groups%',
            ]);
        $services->set(LimitCards::class)
            ->args([service(SettingsStore::class), service(CallLog::class), $clock, $purposes, service(GestureQuota::class), service(PurposeNames::class), service('synapse.toolbox'), service(Timing::class), $gestureNames]);
        $services->set(TasksScreen::class)
            ->args([service(TaskBook::class), service(ScheduledTasks::class), service(TaskPasses::class), service(MapScreen::class), service(SettingsStore::class), $clock, service(Timing::class), $purposes, service(PurposeNames::class), $scheduling, service(PromptScreen::class)]);
        $services->set(PromptScreen::class)
            ->args([service(Prompts::class), service(PromptStore::class), service(PromptEditor::class), service(TaskBook::class), service(PurposeNames::class), service(Timing::class), $clock]);
        $services->set(MapScreen::class)
            ->args([service(TaskBook::class), service(CallLog::class), $clock, service(Timing::class), service(PurposeNames::class), $served, $scheduled]);
        $services->alias(ModelProbe::class, Gateway::class);
        $services->set(AdminController::class)
            ->public()
            ->args([
                service(AdminScreen::class),
                service(SettingsEditor::class),
                service('twig')->nullOnInvalid(),
                service('security.csrf.token_manager')->nullOnInvalid(),
                service('router'),
                $admin['layout'],
                $admin['role'],
                service('security.authorization_checker')->nullOnInvalid(),
                service('security.token_storage')->nullOnInvalid(),
                service(ModelProbe::class),
                $clock,
                service(TasksScreen::class),
                service(MapScreen::class),
                service(PromptScreen::class),
            ])
            ->tag('controller.service_arguments');
    }

    /**
     * @return list<string>
     */
    private static function judgePurposeFaults(mixed $purposes, ?string $value): array
    {
        if (null === $value || !\is_string($purposes) || !is_subclass_of($purposes, Purpose::class)) {
            return [];
        }

        $purpose = $purposes::tryFrom($value);

        if (!$purpose instanceof Purpose) {
            return [\sprintf('synapse.bench.judge_purpose nomme l\'usage « %s », que %s ne déclare pas.', $value, $purposes)];
        }

        return Role::Image === $purpose->role() ? [\sprintf('L\'usage « %s », qui juge les réponses, doit demander un rôle qui écrit du texte.', $value)] : [];
    }

    /**
     * @return list<string>
     */
    private static function summaryPurposeFaults(mixed $purposes, ?string $value): array
    {
        if (null === $value || !\is_string($purposes) || !is_subclass_of($purposes, Purpose::class)) {
            return [];
        }

        $purpose = $purposes::tryFrom($value);

        if (!$purpose instanceof Purpose) {
            return [\sprintf('synapse.summary_purpose nomme l\'usage « %s », que %s ne déclare pas.', $value, $purposes)];
        }

        return Role::Image === $purpose->role() ? [\sprintf('L\'usage « %s », qui résume les fils, doit demander un rôle qui écrit du texte.', $value)] : [];
    }

    /**
     * @return list<string>
     */
    private static function speechPurposeFaults(mixed $purposes, ?string $value): array
    {
        if (null === $value || !\is_string($purposes) || !is_subclass_of($purposes, Purpose::class)) {
            return [];
        }

        $purpose = $purposes::tryFrom($value);

        if (!$purpose instanceof Purpose) {
            return [\sprintf('synapse.speech_purpose nomme l\'usage « %s », que %s ne déclare pas.', $value, $purposes)];
        }

        return Role::Voice === $purpose->role() ? [] : [\sprintf('L\'usage « %s », qui lit les réponses à voix haute, doit demander le rôle « voice ».', $value)];
    }

    private static function embeddingPurposeFault(mixed $purposes, ?string $value): ?string
    {
        if (null === $value || !\is_string($purposes) || !is_subclass_of($purposes, Purpose::class)) {
            return null;
        }

        $purpose = $purposes::tryFrom($value);

        if (!$purpose instanceof Purpose) {
            return \sprintf('synapse.memory.purpose nomme l\'usage « %s », que %s ne déclare pas.', $value, $purposes);
        }

        return Role::Embedding === $purpose->role() ? null : \sprintf('L\'usage « %s », qui calcule les empreintes de la mémoire, doit demander le rôle « embedding ».', $value);
    }

    /**
     * @return list<string>
     */
    private static function transcriptionPurposeFaults(mixed $purposes, ?string $value): array
    {
        if (null === $value || !\is_string($purposes) || !is_subclass_of($purposes, Purpose::class)) {
            return [];
        }

        $purpose = $purposes::tryFrom($value);

        if (!$purpose instanceof Purpose) {
            return [\sprintf('synapse.transcription_purpose nomme l\'usage « %s », que %s ne déclare pas.', $value, $purposes)];
        }

        if (!\in_array($purpose->role(), [Role::Light, Role::Standard, Role::Strong], true)) {
            return [\sprintf('L\'usage « %s », qui écrit ce que dit un son, doit demander un rôle de texte : rapide, courant ou puissant.', $value)];
        }

        return $purpose instanceof NeedsAbilities && \in_array(NeedsAbilities::AUDIO, $purpose->needs(), true) ? [] : [\sprintf('L\'usage « %s », qui écrit ce que dit un son, doit dire dans ses besoins (NeedsAbilities) qu\'il écoute : « audio ».', $value)];
    }

    /**
     * @return list<string>
     */
    private static function textPurposeFaults(mixed $purposes, string $key, ?string $value, string $does): array
    {
        if (null === $value || !\is_string($purposes) || !is_subclass_of($purposes, Purpose::class)) {
            return [];
        }

        $purpose = $purposes::tryFrom($value);

        if (!$purpose instanceof Purpose) {
            return [\sprintf('synapse.%s nomme l\'usage « %s », que %s ne déclare pas.', $key, $value, $purposes)];
        }

        return \in_array($purpose->role(), [Role::Light, Role::Standard, Role::Strong], true) ? [] : [\sprintf('L\'usage « %s », qui %s, doit demander un rôle de texte : rapide, courant ou puissant.', $value, $does)];
    }

    /**
     * @return list<string>
     */
    private static function imagePurposeFaults(mixed $purposes, ?string $value): array
    {
        if (null === $value || !\is_string($purposes) || !is_subclass_of($purposes, Purpose::class)) {
            return [];
        }

        $purpose = $purposes::tryFrom($value);

        if (!$purpose instanceof Purpose) {
            return [\sprintf('synapse.image_purpose nomme l\'usage « %s », que %s ne déclare pas.', $value, $purposes)];
        }

        return Role::Image === $purpose->role() ? [] : [\sprintf('L\'usage « %s », qui dessine les images, doit demander le rôle « image ».', $value)];
    }

    /**
     * @param array{permission: ?string, places: list<string>, seal: ?string} $added
     * @param array<string, list<string>>                                     $toolPlaces
     * @param array<string, RemoteServer>                                     $servers
     */
    private static function refuseAddedServers(array $added, array $toolPlaces, array $servers): void
    {
        if (!class_exists(HttpClient::class) || !class_exists(IpUtils::class)) {
            throw new InvalidConfigurationException('synapse.added_servers demande les paquets symfony/http-client et symfony/http-foundation.');
        }

        if (null === $added['seal'] && !\function_exists('sodium_crypto_secretbox')) {
            throw new InvalidConfigurationException('synapse.added_servers demande l\'extension sodium, ou un service qui chiffre à sa place (added_servers.seal).');
        }

        $faults = [];

        if (null === $added['permission'] || '' === $added['permission']) {
            $faults[] = 'le droit que leurs outils demandent n\'est pas dit (permission).';
        }

        if (\in_array(ToolPlaces::MCP, $added['places'], true)) {
            $faults[] = 'leurs outils ne se redonnent pas au serveur MCP de l\'application (endroit « mcp »).';
        }

        if ([] !== $toolPlaces && [] === $added['places']) {
            $faults[] = 'l\'application place ses outils, et eux ne sont placés nulle part (places).';
        }

        foreach ($servers as $server) {
            if (str_starts_with($server->prefix, AddedServer::PREFIX) || str_starts_with(AddedServer::PREFIX, $server->prefix)) {
                $faults[] = \sprintf('le préfixe « %s » du serveur déclaré « %s » se confond avec le leur, « %s ».', $server->prefix, $server->name, AddedServer::PREFIX);
            }
        }

        if ([] !== $faults) {
            throw new InvalidConfigurationException("Les serveurs ajoutés par les personnes (synapse.added_servers) ne peuvent pas servir :\n  - ".implode("\n  - ", $faults));
        }
    }

    /**
     * Les serveurs MCP distants, par leur nom, une fois vérifiés : un nom, une adresse écrite en
     * toutes lettres ou un préfixe mal formé, deux préfixes qui se confondent, l'endroit « mcp », ou un serveur placé
     * nulle part alors que l'application place ses outils empêchent l'application de démarrer.
     *
     * @param array<string, array{url: string, title: ?string, prefix: ?string, permission: string, places: list<string>, contacts: bool, timeout: float, list_for: int, max_bytes: int}> $clients
     * @param array<string, list<string>>                                                                                                                                                 $toolPlaces
     *
     * Une adresse tirée de l'environnement ne se connaît qu'à l'exécution : le client la vérifie
     * alors, au premier échange
     * @param \Closure(string): bool $literal si une valeur est écrite en toutes lettres, sans variable d'environnement
     *
     * @return array<string, RemoteServer>
     */
    private static function remoteServers(array $clients, array $toolPlaces, \Closure $literal): array
    {
        $servers = [];
        $faults = [];

        foreach ($clients as $name => $client) {
            $name = (string) $name;
            $prefix = $client['prefix'] ?? $name.'_';

            if (1 !== preg_match('/^[a-z][a-z0-9_]{0,31}$/', $name)) {
                $faults[] = \sprintf('« %s » : un serveur se nomme en lettres minuscules, chiffres et « _ », 32 au plus, en commençant par une lettre.', $name);
            }

            if ($literal($client['url']) && !McpHttpClient::reachable($client['url'])) {
                $faults[] = \sprintf('« %s » : son adresse doit commencer par https:// (ou http://).', $name);
            }

            if (1 !== preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,31}$/', $prefix)) {
                $faults[] = \sprintf('« %s » : son préfixe « %s » doit commencer par une lettre, puis lettres, chiffres, « _ » ou « - », 32 au plus.', $name, $prefix);
            }

            if (\in_array(ToolPlaces::MCP, $client['places'], true)) {
                $faults[] = \sprintf('« %s » : les outils d\'un serveur distant ne se redonnent pas au serveur MCP de l\'application (endroit « mcp »).', $name);
            }

            if ([] !== $toolPlaces && [] === $client['places']) {
                $faults[] = \sprintf('« %s » : l\'application place ses outils, et ce serveur n\'est placé nulle part (places).', $name);
            }

            foreach ($servers as $other) {
                if (str_starts_with($prefix, $other->prefix) || str_starts_with($other->prefix, $prefix)) {
                    $faults[] = \sprintf('« %s » et « %s » : leurs préfixes « %s » et « %s » se confondent.', $other->name, $name, $other->prefix, $prefix);
                }
            }

            $servers[$name] = new RemoteServer($name, $client['url'], $client['title'] ?? $name, $prefix, $client['contacts'], $client['timeout'], $client['list_for'], most: $client['max_bytes']);
        }

        if ([] !== $faults) {
            throw new InvalidConfigurationException("Un serveur MCP déclaré sous synapse.mcp_clients ne peut pas servir :\n  - ".implode("\n  - ", $faults));
        }

        return $servers;
    }

    /**
     * @param list<string> $offered
     *
     * @return list<string>
     */
    private static function commonToolFaults(array $offered, ?string $guides, ?string $imagePurpose, ?string $researchPurpose, ?string $browsingPurpose): array
    {
        $faults = [];

        if (\in_array('search_web', $offered, true) && null === $researchPurpose) {
            $faults[] = 'search_web cherche sous un usage : synapse.research_purpose doit le nommer.';
        }

        if (\in_array(WebBrowser::TOOL, $offered, true) && null === $browsingPurpose) {
            $faults[] = 'browse_web fait lire les pages sous un usage : synapse.browsing_purpose doit le nommer.';
        }

        if (\in_array('read_guide', $offered, true) && null === $guides) {
            $faults[] = 'read_guide lit les fiches de méthode : synapse.guides doit nommer leur dossier.';
        }

        if (\in_array('generate_image', $offered, true) && null === $imagePurpose) {
            $faults[] = 'generate_image dessine sous un usage : synapse.image_purpose doit le nommer.';
        }

        return $faults;
    }
}
