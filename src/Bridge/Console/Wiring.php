<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Console;

use ArnaudMoncondhuy\Synapse\Agent\CodeNotRun;
use ArnaudMoncondhuy\Synapse\Agent\CodeSandbox;
use ArnaudMoncondhuy\Synapse\Agent\WebBrowser;
use ArnaudMoncondhuy\Synapse\Bridge\Doctrine\DoctrineConversations;
use ArnaudMoncondhuy\Synapse\Bridge\Doctrine\DoctrineHeldAnswerStore;
use ArnaudMoncondhuy\Synapse\Bridge\Oauth\MetadataController;
use ArnaudMoncondhuy\Synapse\Bridge\Oauth\RegistrationController;
use ArnaudMoncondhuy\Synapse\Bridge\Web\AdminController;
use ArnaudMoncondhuy\Synapse\Bridge\Web\ApiController;
use ArnaudMoncondhuy\Synapse\Bridge\Web\ChatController;
use ArnaudMoncondhuy\Synapse\Bridge\Web\FeaturesController;
use ArnaudMoncondhuy\Synapse\Bridge\Web\InitiativesController;
use ArnaudMoncondhuy\Synapse\Bridge\Web\MemoryController;
use ArnaudMoncondhuy\Synapse\Bridge\Web\UsageController;
use ArnaudMoncondhuy\Synapse\Conversations;
use ArnaudMoncondhuy\Synapse\EncryptsText;
use ArnaudMoncondhuy\Synapse\Feature;
use ArnaudMoncondhuy\Synapse\FeatureMode;
use ArnaudMoncondhuy\Synapse\Features;
use ArnaudMoncondhuy\Synapse\Gateway\KeyedPlatform;
use ArnaudMoncondhuy\Synapse\MissingProviderKey;
use ArnaudMoncondhuy\Synapse\SecretMask;
use ArnaudMoncondhuy\Synapse\SettingsStore;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Psr\Container\ContainerInterface;
use Symfony\Component\DependencyInjection\Exception\EnvNotFoundException;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Contracts\Service\ServiceProviderInterface;
use Twig\Environment;

/**
 * Ce qui manque au branchement du paquet dans l'application : ses tables, et ce que demandent les
 * pages dont les routes sont importées. Une partie du paquet que l'application ne branche pas ne
 * manque de rien. Chaque manque se dit en une phrase, avec la commande ou la ligne à écrire.
 */
final readonly class Wiring
{
    /** Les tables sans lesquelles ce que l'application a branché ne marche pas. */
    public const string NEEDED = 'needed';

    /** Les tables que lisent les pages de suivi : elles manquent dès que leurs routes sont importées. */
    public const string PAGES = 'pages';

    /** Les tables que lit seulement une application qui appelle elle-même leur service. */
    public const string OPTIONAL = 'optional';

    /** La table des morceaux de la mémoire, que Doctrine ne crée pas. */
    public const string CHUNKS = 'chunks';

    private const string ABSENT_VARIABLE = '/^Environment variable not found: "([A-Za-z0-9_]+)"\.?$/D';

    private const array CHAT = [ChatController::class, ApiController::class, MemoryController::class, FeaturesController::class, InitiativesController::class, UsageController::class];

    private const array OAUTH = [MetadataController::class, RegistrationController::class];

    /**
     * @param ContainerInterface               $services  les services branchés : les contrôleurs du paquet sous leur classe, `router`, `twig`, `csrf`, `security`, `assets`, `translator` et `asset_mapper`
     * @param ?string                          $adminRole le droit qui ouvre les pages de suivi, ou nul quand l'application garde l'adresse
     * @param array<string, list<string>>      $tables    les tables que lisent les rangements en place, par sorte
     * @param ?Conversations                   $encrypted les conversations, quand l'application a nommé un chiffreur
     * @param ?DoctrineHeldAnswerStore         $held      les réponses gardées dans la table du paquet, quand l'application a nommé un chiffreur
     * @param ?string                          $traces    la table des traces, quand elles sont coupées
     * @param list<string>                     $clear     ce qui est branché et garde du texte en clair hors des conversations
     * @param array<string, string>            $layouts   les gabarits de l'application que les pages étendent : `admin` pour le suivi, `chat` pour la discussion et les connecteurs
     * @param ?ServiceProviderInterface<mixed> $keyed     les plateformes que le paquet sert avec la clé de l'application, sous le nom que les réglages leur donnent
     * @param ?SettingsStore                   $settings  les réglages, qui disent quelles plateformes servent
     * @param ?CodeSandbox                     $sandbox   le bac à sable, quand l'application demande l'outil qui s'en sert
     * @param ?WebBrowser                      $browser   le navigateur, quand l'application demande l'outil qui s'en sert
     */
    public function __construct(
        private ContainerInterface $services,
        private ?Connection $connection,
        private ?string $adminRole,
        private array $tables = [],
        private ?Conversations $encrypted = null,
        private ?DoctrineHeldAnswerStore $held = null,
        private ?string $traces = null,
        private array $clear = [],
        private array $layouts = [],
        private ?ServiceProviderInterface $keyed = null,
        private ?SettingsStore $settings = null,
        private ?CodeSandbox $sandbox = null,
        private ?Features $features = null,
        private ?WebBrowser $browser = null,
    ) {
    }

    /**
     * @return list<string> ce qui empêche une partie branchée de marcher
     */
    public function faults(): array
    {
        return [...$this->tableFaults(), ...$this->pageFaults(), ...$this->cipherFaults(), ...$this->keyFaults(true), ...$this->sandboxFaults(), ...$this->browserFaults()];
    }

    /**
     * @return list<string> ce qui n'est un manque que pour certaines applications
     */
    public function notes(): array
    {
        $notes = [];

        try {
            $missing = [...$this->pagesRouted() ? [] : $this->missing(self::PAGES), ...$this->missing(self::OPTIONAL)];
            $needed = $this->missingInUse();
        } catch (Exception) {
            $missing = $needed = [];
        }

        if ([] !== $missing && [] !== $needed) {
            $notes[] = \sprintf('%d autres tables du paquet, utiles seulement à une application qui s\'en sert, sont absentes aussi : la même migration les crée, et elles restent vides tant que rien ne les lit.', \count($missing));
        } elseif ([] !== $missing) {
            $notes[] = \sprintf('des tables du paquet, utiles seulement à une application qui s\'en sert, sont absentes de la base : %s. Les créer : bin/console doctrine:migrations:diff, puis bin/console doctrine:migrations:migrate.', implode(', ', $missing));
        }

        if ($this->routed([ChatController::class]) && $this->services->has(ChatController::class) && !$this->services->has('asset_mapper')) {
            $notes[] = 'la fenêtre de discussion est branchée sans AssetMapper. Si l\'application ne sert pas ses scripts autrement : composer require symfony/asset-mapper, puis composer require symfony/stimulus-bundle.';
        }

        if ($this->pagesRouted() && !$this->services->has('translator')) {
            $notes[] = 'les pages de suivi sont branchées sans les traductions de Symfony : le gabarit du design system y montre le nom de ses textes (« skip.content ») à leur place. Si les pages l\'étendent : composer require symfony/translation.';
        }

        $pages = array_values(array_filter(self::CHAT, fn (string $class): bool => ApiController::class !== $class && $this->services->has($class)));

        if (!$this->consentAsked() && $this->routed($pages) && $this->layoutMissing('chat')) {
            $notes[] = \sprintf('synapse.chat.layout nomme le gabarit « %s », qui n\'existe pas : les pages entières de la discussion (chat.php) ne s\'affichent pas. Y écrire le gabarit de l\'application, sauf si elle ne montre que la fenêtre posée dans ses propres pages.', $this->layouts['chat']);
        }

        if (false === $this->sandbox?->placed()) {
            $notes[] = 'l\'outil run_code est demandé sans l\'adresse du bac à sable : il ne se présente pas. Écrire celle-ci sous synapse.code_sandbox (« /run/code-sandbox/socket ») là où le service est posé.';
        }

        if (false === $this->browser?->placed()) {
            $notes[] = 'l\'outil browse_web est demandé sans l\'adresse du navigateur : il ne se présente pas. Écrire celle-ci sous synapse.browser (« /run/browser/socket ») là où le service est posé.';
        }

        return [...$notes, ...$this->cipherNotes(), ...$this->keyFaults(false)];
    }

    /**
     * Si le bac à sable exécute un programme, là où l'outil qui s'en sert se présente.
     *
     * @return list<string>
     */
    private function sandboxFaults(): array
    {
        if (null === $this->sandbox || !$this->sandbox->placed() || !$this->presents(Feature::RunCode, CodeSandbox::TOOL)) {
            return [];
        }

        try {
            $run = $this->sandbox->run('print(6 * 7)');
        } catch (CodeNotRun) {
            $run = null;
        }

        return '42' === trim($run->stdout ?? '') ? [] : ['Le bac à sable de l\'outil run_code n\'exécute rien à l\'adresse que donne synapse.code_sandbox. Vérifier que le service code-sandbox tourne, que ce processus reçoit son volume (sandbox/compose.yaml le montre), et qu\'il a le droit d\'écrire dans la prise.'];
    }

    /**
     * Si le navigateur est prêt à ouvrir une page, là où l'outil qui s'en sert se présente.
     *
     * @return list<string>
     */
    private function browserFaults(): array
    {
        if (null === $this->browser || !$this->browser->placed() || !$this->presents(Feature::BrowseWeb, WebBrowser::TOOL) || $this->browser->answers()) {
            return [];
        }

        return ['Le navigateur de l\'outil browse_web ne répond pas à l\'adresse que donne synapse.browser, ou n\'a pas de quoi sortir vers internet. Vérifier que les services browser et browser-relay tournent, que ce processus reçoit leur volume (browser/compose.yaml le montre), et qu\'il a le droit d\'écrire dans la prise.'];
    }

    /**
     * Si les réglages laissent cet outil se présenter. Des réglages qui manquent ou ne se lisent pas
     * laissent croire que l'option est active : ils se jugent ailleurs.
     */
    private function presents(Feature $feature, string $tool): bool
    {
        try {
            return FeatureMode::Off !== $this->features?->modeOf($feature) && false !== $this->features?->toolOn($tool);
        } catch (\Throwable) {
            return true;
        }
    }

    /**
     * Les clés que l'application ne donne pas, par son service ou par sa configuration, ou qui ne
     * peuvent pas servir, demandées sans appeler aucun fournisseur.
     *
     * @param bool $used celles des plateformes que les réglages font servir, ou les autres
     *
     * @return list<string>
     */
    private function keyFaults(bool $used): array
    {
        $faults = [];

        foreach (array_keys($this->keyed?->getProvidedServices() ?? []) as $name) {
            $fault = $used === $this->serves($name) ? $this->keyFault($name) : null;

            if (null !== $fault) {
                $faults[] = $fault.($used ? ' Un modèle des réglages en a besoin : lui donner sa valeur là où l\'application la garde.' : ' Aucun modèle choisi n\'en a besoin pour l\'instant.');
            }
        }

        return $faults;
    }

    /**
     * Une variable d'environnement absente ou mal écrite empêche la plateforme de se construire. Le
     * message de l'erreur peut citer une valeur : seul le nom d'une variable en est repris.
     */
    private function keyFault(string $name): ?string
    {
        try {
            $platform = $this->keyed?->get($name);

            if ($platform instanceof KeyedPlatform) {
                $platform->checkKey();
            }
        } catch (MissingProviderKey $missing) {
            return $missing->getMessage();
        } catch (EnvNotFoundException $absent) {
            return 1 === preg_match(self::ABSENT_VARIABLE, $absent->getMessage(), $found)
                ? \sprintf('Il manque à « %s » la variable d\'environnement %s.', $name, $found[1])
                : \sprintf('Il manque à « %s » une valeur que sa configuration va chercher dans l\'environnement ou dans un fichier.', $name);
        } catch (\Throwable $failure) {
            return \sprintf('« %s » ne se construit pas (%s) : vérifier ce que la configuration de synapse lui donne.', $name, new \ReflectionClass($failure)->getShortName());
        }

        return null;
    }

    /**
     * Si un modèle que les réglages choisissent, secours compris, passe par cette plateforme. Des
     * réglages qui manquent ou ne se lisent pas laissent croire que oui.
     */
    private function serves(string $platform): bool
    {
        try {
            $settings = $this->settings?->current()?->settings();
        } catch (\Throwable) {
            $settings = null;
        }

        return null === $settings || array_any($settings->usedModels(), static fn (string $name): bool => $platform === $settings->model($name)?->platform);
    }

    /**
     * @return list<string>
     */
    private function cipherFaults(): array
    {
        if (null === $this->encrypted) {
            return [];
        }

        if (!$this->encrypted instanceof EncryptsText || !$this->encrypted->encryptsText()) {
            return [\sprintf('Les conversations se rangent dans %s, qui ne dit pas les chiffrer : synapse.conversation_cipher n\'y change rien. Ne pas remplacer le service %s, ou chiffrer dans le sien et implémenter EncryptsText.', $this->encrypted::class, Conversations::class)];
        }

        try {
            return $this->encrypted instanceof DoctrineConversations && false === $this->encrypted->cipherWorks() ? ['Le chiffreur des conversations (synapse.conversation_cipher) ne marche pas pour le compte du fil le plus récent : il ne rend pas un texte chiffré, ou ne rouvre pas ce qu\'il a chiffré. Vérifier sa clé et le service qui le porte.'] : [];
        } catch (Exception) {
            return [];
        }
    }

    /**
     * @return list<string>
     */
    private function cipherNotes(): array
    {
        if (null === $this->encrypted) {
            return [];
        }

        $notes = [] === $this->clear ? [] : [\sprintf('les conversations sont chiffrées, mais ceci, qui est branché, garde du texte en clair : %s.', implode(', ', $this->clear))];

        if ($this->keptBefore(fn (): bool => null !== $this->traces && false !== $this->connection?->fetchOne($this->connection->getDatabasePlatform()->modifyLimitQuery('SELECT 1 FROM '.$this->traces, 1)))) {
            $notes[] = 'les traces des appels sont coupées, mais celles d\'avant sont encore en clair dans la base, avec ce que les conversations disaient. Les effacer : bin/console synapse:traces:purge --all.';
        }

        if ($this->keptBefore(fn (): bool => $this->encrypted instanceof DoctrineConversations && $this->encrypted->keepsClearText()) || $this->keptBefore(fn (): bool => true === $this->held?->keepsClearText())) {
            $notes[] = 'des conversations ou des réponses gardées, écrites sans le chiffreur, sont encore en clair dans la base. Les chiffrer : bin/console synapse:conversations:encrypt.';
        }

        return $notes;
    }

    /**
     * Ce que la base répond ; non quand elle ne se lit pas, ce que le contrôle des tables dit déjà.
     *
     * @param \Closure(): bool $asked
     */
    private function keptBefore(\Closure $asked): bool
    {
        try {
            return $asked();
        } catch (Exception) {
            return false;
        }
    }

    /**
     * @return list<string>
     */
    private function tableFaults(): array
    {
        try {
            $missing = $this->missingInUse();
            $chunks = $this->missing(self::CHUNKS);
        } catch (Exception $failure) {
            return [\sprintf('La base de données ne se lit pas ; vérifier DATABASE_URL et que la base existe : %s', SecretMask::hideInFailure($failure->getMessage()))];
        }

        $faults = [];

        if ([] !== $missing) {
            $faults[] = \sprintf('Des tables du paquet sont absentes de la base : %s. Les créer : bin/console doctrine:migrations:diff, puis bin/console doctrine:migrations:migrate.', implode(', ', $missing));
        }

        if ([] !== $chunks) {
            $faults[] = \sprintf('La table des morceaux de la mémoire, %s, est absente de la base, et Doctrine ne la crée pas : jouer dans une migration ce que rend PostgresMemoryChunks::schema().', implode(', ', $chunks));
        }

        return $faults;
    }

    /**
     * @return list<string>
     */
    private function pageFaults(): array
    {
        $faults = [];

        if ($this->pagesRouted()) {
            if (!$this->services->has('twig') || !$this->services->has('csrf') || !$this->services->has('assets')) {
                $faults[] = AdminController::missing($this->services->has('twig'), $this->services->has('csrf'), $this->services->has('assets'));
            }

            if (null !== $this->adminRole && !$this->services->has('security')) {
                $faults[] = AdminController::withoutSecurity($this->adminRole);
            }
        }

        if ($this->routed(array_values(array_filter(self::CHAT, fn (string $class): bool => !$this->services->has($class))))) {
            $faults[] = 'Les routes de la discussion (chat.php ou api.php) sont importées sans que la discussion soit branchée : nommer le service qui implémente ChatSetup sous synapse.chat.setup, dans config/packages/synapse.yaml, ou retirer ces routes.';
        }

        if ($this->routed(array_values(array_filter(self::OAUTH, fn (string $class): bool => !$this->services->has($class))))) {
            $faults[] = 'Les routes des connecteurs (oauth.php) sont importées sans que les connecteurs soient branchés : écrire synapse.mcp_oauth dans config/packages/synapse.yaml, ou retirer ces routes.';
        }

        return [...$faults, ...$this->layoutFaults()];
    }

    /**
     * L'accord d'un connecteur se demande toujours sur une page entière, comme le suivi se lit.
     *
     * @return list<string>
     */
    private function layoutFaults(): array
    {
        $faults = [];

        if ($this->pagesRouted() && $this->layoutMissing('admin')) {
            $faults[] = \sprintf('synapse.admin.layout nomme le gabarit « %s », qui n\'existe pas : les pages de suivi de l\'IA ne s\'affichent pas. Y écrire le gabarit de l\'application que ces pages étendent.', $this->layouts['admin']);
        }

        if ($this->consentAsked() && $this->layoutMissing('chat')) {
            $faults[] = \sprintf('synapse.chat.layout nomme le gabarit « %s », qui n\'existe pas : la page où l\'on accepte un connecteur ne s\'affiche pas. Y écrire le gabarit de l\'application que cette page étend.', $this->layouts['chat']);
        }

        return $faults;
    }

    private function consentAsked(): bool
    {
        return $this->routed(array_values(array_filter(self::OAUTH, $this->services->has(...))));
    }

    private function layoutMissing(string $part): bool
    {
        $twig = $this->services->has('twig') ? $this->services->get('twig') : null;

        return $twig instanceof Environment && isset($this->layouts[$part]) && !$twig->getLoader()->exists($this->layouts[$part]);
    }

    /**
     * @return list<string> les tables absentes que lit une partie branchée
     */
    private function missingInUse(): array
    {
        return [...$this->missing(self::NEEDED), ...$this->pagesRouted() ? $this->missing(self::PAGES) : []];
    }

    /**
     * Chaque table se lit, au lieu de se chercher dans la liste des tables : l'application peut en
     * écarter celles du paquet (`doctrine.dbal.schema_filter`).
     *
     * @return list<string>
     */
    private function missing(string $kind): array
    {
        if (null === $this->connection) {
            return [];
        }

        $missing = [];

        foreach ($this->tables[$kind] ?? [] as $table) {
            try {
                $this->connection->executeQuery('SELECT 1 FROM '.$table.' WHERE 1 = 0')->free();
            } catch (TableNotFoundException) {
                $missing[] = $table;
            }
        }

        return $missing;
    }

    private function pagesRouted(): bool
    {
        return $this->routed([AdminController::class]);
    }

    /**
     * @param list<class-string> $controllers
     */
    private function routed(array $controllers): bool
    {
        $router = $this->services->has('router') ? $this->services->get('router') : null;

        if ([] === $controllers || !$router instanceof RouterInterface) {
            return false;
        }

        foreach ($router->getRouteCollection() as $route) {
            $controller = $route->getDefault('_controller');
            $class = \is_array($controller) ? $controller[0] ?? null : $controller;

            if (\is_string($class) && \in_array(explode('::', $class)[0], $controllers, true)) {
                return true;
            }
        }

        return false;
    }
}
