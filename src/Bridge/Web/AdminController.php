<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Web;

use ArnaudMoncondhuy\Synapse\CallQuery;
use ArnaudMoncondhuy\Synapse\CallTrace;
use ArnaudMoncondhuy\Synapse\Editing\KnownModel;
use ArnaudMoncondhuy\Synapse\Editing\PromptEditor;
use ArnaudMoncondhuy\Synapse\Editing\SettingsEditor;
use ArnaudMoncondhuy\Synapse\ModelProbe;
use ArnaudMoncondhuy\Synapse\Outcome;
use ArnaudMoncondhuy\Synapse\SecretMask;
use ArnaudMoncondhuy\Synapse\SettingsRejected;
use Psr\Clock\ClockInterface;
use Symfony\Component\Asset\Packages;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Twig\Environment;

/**
 * Les pages de l'IA, en deux groupes. Le suivi dit ce qu'elle a fait et ce que cela coûte : la vue
 * d'ensemble, les tâches (en liste ou en carte), les dépenses, le journal des appels. Les réglages
 * disent ce qui se change : les modèles, les outils et les options, les limites.
 *
 * Chaque page demande le droit que l'application a nommé ; sans droit nommé, elle laisse à
 * l'application le soin de garder l'adresse. Tout ce qui écrit demande en plus le jeton que les
 * formulaires portent.
 */
final readonly class AdminController
{
    public const string TOKEN = 'synapse_admin';

    /** Les trois pages de réglages : pour chacune, sa route et son onglet. */
    private const array SECTIONS = [
        'models' => ['synapse_admin_settings', 'models'],
        'limits' => ['synapse_admin_limits', 'limits'],
        'features' => ['synapse_admin_features', 'tools'],
    ];

    /** Les parties de l'onglet « Outils et options » ; la première s'ouvre d'office. */
    private const array PARTS = ['options', 'protections', 'outils'];

    /** La vue des appels qui montre ceux qui passent par MCP. */
    private const string MCP_VIEW = 'mcp';

    public const string EXPIRED = 'La page a expiré. Rechargez-la, puis recommencez.';

    public const string NOT_JSON = 'Le document n\'est pas un JSON lisible : il y manque sans doute une virgule, un guillemet ou une accolade.';

    public const string NOT_OBJECT = 'Le document doit être un objet JSON, entre accolades.';

    public const string SAVED = 'Les réglages sont enregistrés : ils servent dès le prochain appel.';

    /** Ce que la trace d'un appel donne à lire, une rubrique à la fois. */
    public const array TRACE_VIEWS = ['consigne' => 'Instructions', 'messages' => 'Messages', 'outils' => 'Outils', 'reponse' => 'Réponse', 'brut' => 'Échange brut'];

    /** L'auteur d'une version enregistrée sans compte connecté. */
    public const string ANONYMOUS = 'écran';

    /**
     * @param string  $layout le gabarit de l'application que les pages étendent
     * @param ?string $role   le droit qu'il faut pour les ouvrir, ou nul quand l'application garde l'adresse
     */
    public function __construct(
        private AdminScreen $screen,
        private SettingsEditor $editor,
        private ?Environment $twig,
        private ?CsrfTokenManagerInterface $tokens,
        private UrlGeneratorInterface $urls,
        private string $layout,
        private ?string $role = null,
        private ?AuthorizationCheckerInterface $authorization = null,
        private ?TokenStorageInterface $tokenStorage = null,
        private ?ModelProbe $probe = null,
        private ClockInterface $clock = new NativeClock(),
        private ?TasksScreen $tasks = null,
        private ?MapScreen $map = null,
        private ?PromptScreen $prompts = null,
    ) {
    }

    /**
     * Tient la place des pages quand un paquet leur manque : l'application démarre, et la page
     * ouverte dit lequel.
     */
    public static function unwired(): self
    {
        throw new \LogicException(self::missing(class_exists(Environment::class), interface_exists(CsrfTokenManagerInterface::class)));
    }

    /**
     * Ce qu'il faut ajouter à l'application pour que les pages s'ouvrent.
     *
     * @param bool $twig   si Twig est branché
     * @param bool $tokens si la protection des formulaires est branchée
     * @param bool $assets si les feuilles de style des pages trouvent leur adresse
     */
    public static function missing(bool $twig, bool $tokens, bool $assets = true): string
    {
        $packages = array_keys(array_filter([
            'symfony/twig-bundle' => !$twig,
            'symfony/security-csrf' => !$tokens && !interface_exists(CsrfTokenManagerInterface::class),
            'symfony/asset' => !$assets && !class_exists(Packages::class),
        ]));

        if ([] !== $packages) {
            return \sprintf('Il manque aux pages de suivi de l\'IA %1$s : composer require %2$s', implode(' et ', $packages), implode(' ', $packages));
        }

        if ($tokens) {
            return 'Les pages de suivi de l\'IA demandent les adresses de leurs feuilles de style : écrire assets: true sous framework, dans config/packages/framework.yaml.';
        }

        return 'Les pages de suivi de l\'IA demandent la protection des formulaires : écrire csrf_protection: true et session: true sous framework, dans config/packages/framework.yaml.';
    }

    public static function withoutSecurity(string $role): string
    {
        return \sprintf('Les pages de suivi de l\'IA demandent le droit « %s » (synapse.admin.role), et la sécurité de Symfony n\'est pas branchée : composer require symfony/security-bundle, ou écrire role: null sous synapse.admin si l\'application garde elle-même l\'adresse.', $role);
    }

    public function overview(): Response
    {
        $this->guard();

        return $this->render('overview', 'overview', $this->screen->overview());
    }

    public function calls(Request $request): Response
    {
        $this->guard();
        $text = static fn (string $value): ?string => '' === trim($value) ? null : trim($value);
        $purpose = $text($request->query->getString('usage'));
        $model = $text($request->query->getString('modele'));
        $account = $text($request->query->getString('compte'));
        $issue = $request->query->getString('issue');
        $outcome = Outcome::tryFrom($issue);
        $unsuccessful = AdminScreen::UNSUCCESSFUL === $issue;
        $day = AdminScreen::readDate('!Y-m-d', $request->query->getString('jour'));
        $run = $text($request->query->getString('reponse'));
        $period = null === $day ? AdminScreen::readPeriod($request->query->getString('periode')) : null;
        $query = new CallQuery($purpose, $outcome, $day ?? $period['since'] ?? null, $day?->modify('+1 day') ?? $period['until'] ?? null, $run, $model, $account, unsuccessful: $unsuccessful);

        $view = $request->query->getString('vue');
        $mcpCalls = $this->screen->mcpCalls();

        if (self::MCP_VIEW === $view) {
            return $this->render('mcp_calls', 'calls', ['calls' => $mcpCalls]);
        }

        $byRun = 'reponses' === $view;
        $page = $request->query->getInt('page', 1);
        $listed = $this->screen->calls($query, $byRun ? 1 : $page);

        return $this->render('calls', 'calls', ($byRun ? $this->screen->runs($query, $page) + $listed : $listed) + [
            'by_run' => $byRun,
            'answer' => $run,
            'period_text' => $period['text'] ?? '',
            'mcp' => [] !== $mcpCalls,
            'erased' => $request->query->has('effacees') ? $request->query->getInt('effacees') : null,
            'filter' => ['usage' => $purpose ?? '', 'modele' => $model ?? '', 'compte' => $account ?? '', 'issue' => $unsuccessful ? $issue : ($outcome->value ?? ''), 'jour' => $day?->format('Y-m-d') ?? '', 'periode' => null === $period ? '' : AdminScreen::period($period['since'], $period['until']), 'vue' => $byRun ? 'reponses' : ''],
        ]);
    }

    /**
     * Efface toutes les traces : le journal des appels reste, sans la consigne ni les messages.
     */
    public function eraseTraces(Request $request): Response
    {
        $this->guard();
        $this->checkToken($request);

        return new RedirectResponse($this->urls->generate('synapse_admin_calls', ['effacees' => $this->screen->eraseTraces()]), Response::HTTP_SEE_OTHER);
    }

    public function call(Request $request, string $id): Response
    {
        $this->guard();
        $view = $request->query->getString('vue');
        $call = $this->screen->call($id) ?? throw new NotFoundHttpException();

        return $this->render('call', 'calls', $call + [
            'view' => \array_key_exists($view, self::TRACE_VIEWS) ? $view : self::firstTraceView($call['trace'] ?? null),
            'views' => self::TRACE_VIEWS,
            'list' => self::listFilters($request->query->all()['liste'] ?? null),
        ]);
    }

    /**
     * La rubrique d'une trace qui s'ouvre d'abord : la première qui a quelque chose à lire.
     */
    private static function firstTraceView(mixed $trace): string
    {
        return !$trace instanceof CallTrace ? 'consigne' : match (true) {
            '' !== ($trace->system ?? '') => 'consigne',
            [] !== $trace->messages => 'messages',
            '' !== ($trace->answer ?? '') => 'reponse',
            [] !== $trace->toolCalls => 'outils',
            null !== $trace->request || null !== $trace->response => 'brut',
            default => 'consigne',
        };
    }

    public function spending(Request $request): Response
    {
        $this->guard();
        $query = $request->query;
        $now = $this->clock->now();
        $today = $now->setTime(0, 0);
        $period = $query->getString('periode', '30');
        $month = AdminScreen::readDate('!Y-m', $query->getString('mois'));
        $from = AdminScreen::readDate('!Y-m-d', $query->getString('du'));
        $to = AdminScreen::readDate('!Y-m-d', $query->getString('au'));

        $hour = $now->setTime((int) $now->format('H'), 0);
        $asked = $period;

        [$since, $until, $period] = match (true) {
            'mois' === $period && null !== $month => [$month, $month->modify('first day of next month'), 'mois'],
            'dates' === $period && null !== $from && null !== $to && $from <= $to => [$from, min($to->modify('+1 day'), $from->modify(\sprintf('+%d days', AdminScreen::LONGEST))), 'dates'],
            '24h' === $period => [$hour->modify('-23 hours'), $hour->modify('+1 hour'), '24h'],
            \in_array($period, ['7', '90'], true) => [$today->modify(\sprintf('-%d days', (int) $period - 1)), $today->modify('+1 day'), $period],
            default => [$today->modify('-29 days'), $today->modify('+1 day'), '30'],
        };

        $text = static fn (string $value): ?string => '' === trim($value) ? null : trim($value);
        $filter = new CallQuery(purpose: $text($query->getString('usage')), model: $text($query->getString('modele')), account: $text($query->getString('compte')));
        $measure = \array_key_exists($query->getString('mesure'), AdminScreen::MEASURES) ? $query->getString('mesure') : 'cout';
        $misread = match ($asked) {
            'dates' => null === $from || null === $to ? 'Il faut les deux dates pour lire une période : la page montre les 30 derniers jours.' : ($from > $to ? 'La première date vient après la seconde : la page montre les 30 derniers jours.' : null),
            'mois' => null === $month ? 'Ce mois ne se lit pas : la page montre les 30 derniers jours.' : null,
            default => null,
        };

        return $this->render('spending', 'spending', $this->screen->spending($since, $until, $filter, $measure) + [
            'misread' => $misread,
            'filter' => [
                'periode' => $period,
                'mois' => $month?->format('Y-m') ?? '',
                'du' => $from?->format('Y-m-d') ?? '',
                'au' => $to?->format('Y-m-d') ?? '',
                'usage' => $filter->purpose ?? '',
                'modele' => $filter->model ?? '',
                'compte' => $filter->account ?? '',
                'mesure' => $measure,
            ],
        ]);
    }

    /**
     * La carte : ce qui lance chaque tâche, d'après le code et d'après le journal.
     */
    public function map(Request $request): Response
    {
        $this->guard();

        if (null === $this->map) {
            throw new NotFoundHttpException();
        }

        return $this->render('map', 'tasks', $this->map->view($request->query->getString('periode', MapScreen::DEFAULT_PERIOD)));
    }

    /**
     * La liste des tâches : celles que l'application déclare, les usages qu'aucune ne déclare, et ce
     * que l'assistant fera plus tard.
     */
    public function tasks(Request $request): Response
    {
        $this->guard();

        if (null === $this->tasks) {
            throw new NotFoundHttpException();
        }

        return $this->render('tasks', 'tasks', $this->tasks->view($request->query->getString('periode', MapScreen::DEFAULT_PERIOD)) + [
            'stopped' => $request->query->has('arretee'),
        ]);
    }

    /**
     * Arrête d'un geste une tâche que l'assistant a posée.
     */
    public function stopTask(Request $request, string $id): Response
    {
        $this->guard();
        $this->checkToken($request);

        if (null === $this->tasks || !$this->tasks->stop($id, $this->author())) {
            throw new NotFoundHttpException();
        }

        return new RedirectResponse($this->urls->generate('synapse_admin_tasks', ['arretee' => 1]), Response::HTTP_SEE_OTHER);
    }

    /**
     * Une consigne que l'application laisse modifier : son texte, ses variables, ses versions. Un
     * texte qui perd une variable ou un mot dont le code dépend ne s'enregistre qu'une fois confirmé,
     * comme celui qui remplacerait une version arrivée pendant que la personne écrivait.
     */
    public function prompt(Request $request, string $name): Response
    {
        $this->guard();
        $prompt = $this->prompts?->find($name);

        if (null === $this->prompts || null === $prompt) {
            throw new NotFoundHttpException();
        }

        $from = $request->query->getString('depuis');

        if (!$request->isMethod('POST')) {
            $version = $request->query->getString('version');
            $draft = '' === $version ? null : $this->prompts->textOf($prompt, $version) ?? throw new NotFoundHttpException();

            return $this->render('prompt', 'tasks', $this->prompts->view($prompt, $draft, $from));
        }

        $this->checkToken($request);
        $note = self::note($request->request->all());
        $action = $request->request->getString('do');

        if ('restore' === $action) {
            $this->prompts->restore($prompt, $this->author(), $note);

            return $this->toPrompt($name, $from);
        }

        $text = PromptEditor::tidy($request->request->getString('text'));
        $again = fn (array $more, int $status): Response => $this->render('prompt', 'tasks', $more + $this->prompts->view($prompt, $text, $from) + ['note' => $note], $status);
        $faults = $prompt->faultsOf($text);

        if ([] !== $faults) {
            return $again(['rejected' => $faults], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if ('preview' === $action) {
            return $again(['preview' => $prompt->preview($text)], Response::HTTP_OK);
        }

        $doubts = [...$this->prompts->overtaken($prompt, $text, $request->request->get('seen')), ...$prompt->lossesOf($text)];

        if ([] !== $doubts && 'confirm' !== $action) {
            return $again(['doubts' => $doubts], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $this->prompts->save($prompt, $text, $this->author(), $note);

        return $this->toPrompt($name, $from);
    }

    private function toPrompt(string $name, string $from): Response
    {
        return new RedirectResponse($this->urls->generate('synapse_admin_prompt', ['name' => $name, 'enregistre' => 1] + ('' === $from ? [] : ['depuis' => $from])), Response::HTTP_SEE_OTHER);
    }

    /**
     * Met fin tout de suite à la pause d'un modèle mis de côté : le prochain appel le réessaie.
     */
    public function retryModel(Request $request): Response
    {
        $this->guard();
        $this->checkToken($request);
        $model = trim($request->request->getString('model'));

        if ('' !== $model) {
            $this->screen->retryModel($model);
        }

        $back = $request->request->getString('back');

        return new RedirectResponse($this->urls->generate('overview' === $back ? 'synapse_admin' : 'synapse_admin_settings', ['reessaye' => $model]), Response::HTTP_SEE_OTHER);
    }

    public function settings(Request $request, string $section = 'models'): Response
    {
        $this->guard();
        $section = \array_key_exists($section, self::SECTIONS) ? $section : 'models';
        $tab = self::SECTIONS[$section][1];

        if (!$request->isMethod('POST')) {
            return $this->render('settings', $tab, $this->screen->settingsView('limits' === $section, $request->query->getString('a-part')) + ['section' => $section, 'part' => self::part($request)]);
        }

        $this->checkToken($request);
        $form = $request->request->all();

        return $this->save($this->screen->quickEdit($form), self::note($form), 'settings', fn (array $faults): array => $this->screen->settingsView('limits' === $section, $request->request->getString('a-part')) + ['form' => $form, 'rejected' => $faults, 'section' => $section, 'part' => self::part($request)], $tab, self::SECTIONS[$section][0], 'features' === $section && self::PARTS[0] !== self::part($request) ? ['partie' => self::part($request)] : []);
    }

    public function catalog(Request $request): Response
    {
        $this->guard();

        return $this->render('catalog', 'models', $this->screen->catalogView(self::catalogFilters($request->query->all())));
    }

    public function catalogToggle(Request $request): Response
    {
        $this->guard();
        $this->checkToken($request);
        $form = $request->request->all();
        $filters = self::catalogFilters($form);
        $id = \is_string($form['id'] ?? null) ? $form['id'] : '';
        $enable = '1' === ($form['enable'] ?? '');
        $name = \is_string($form['name'] ?? null) ? $form['name'] : '';

        if ($enable && $this->screen->hasLeft($id, $name)) {
            $gone = \sprintf('« %s » n\'est plus dans les réglages : le bouton « Les versions » permet de revenir à une version qui l\'avait.', $name);

            return 'json' === $request->getPreferredFormat()
                ? new JsonResponse(['message' => $gone], Response::HTTP_UNPROCESSABLE_ENTITY)
                : $this->render('catalog', 'models', $this->screen->catalogView($filters) + ['rejected' => [$gone]], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        [$document, $usedBy] = $this->screen->toggleModel($id, $enable, $name);

        if ('json' === $request->getPreferredFormat()) {
            return $this->toggleAnswer($document, $usedBy, $id, $enable ? '' : $name);
        }

        if ([] !== $usedBy) {
            return $this->render('catalog', 'models', $this->screen->catalogView($filters) + ['refused' => ['model' => $id, 'by' => $usedBy]], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->save($document, null, 'catalog', fn (array $faults): array => $this->screen->catalogView($filters) + ['rejected' => $faults], 'models', 'synapse_admin_catalog', $filters);
    }

    /**
     * La réponse à l'interrupteur du catalogue qui s'envoie sans recharger la page : l'état
     * enregistré et la version en vigueur, ou la raison du refus.
     *
     * @param array<string, mixed> $document
     * @param list<string>         $usedBy
     * @param string               $only     l'entrée des réglages que la demande vise ; vide, toute entrée de ce modèle
     */
    private function toggleAnswer(array $document, array $usedBy, string $id, string $only): JsonResponse
    {
        if ([] !== $usedBy) {
            return new JsonResponse(['message' => \sprintf('« %s » ne peut pas être désactivé : il sert encore à %s. Changez d\'abord ce choix dans l\'onglet « Modèles ».', $id, implode(', ', $usedBy))], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $this->editor->save($document, $this->author(), null);
        } catch (SettingsRejected $rejected) {
            return new JsonResponse(['message' => 'Les réglages sont refusés : '.implode(' ; ', $rejected->faults)], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $version = $this->screen->currentVersion();
        $active = false;

        foreach ((array) ($document['models'] ?? []) as $name => $model) {
            $active = $active || ('' === $only || $only === (string) $name) && $id === (\is_array($model) && \is_string($model['model'] ?? null) && '' !== $model['model'] ? $model['model'] : (string) $name);
        }

        return new JsonResponse([
            'active' => $active,
            'version' => null === $version ? null : \sprintf('En vigueur : la version du %s, par %s.', $version['saved_at'], $version['author']),
        ]);
    }

    /**
     * Ce que le catalogue retient de la demande : la recherche, les filtres et le tri.
     *
     * @param array<array-key, mixed> $input
     *
     * @return array<string, string|list<string>>
     */
    private static function catalogFilters(array $input): array
    {
        $filters = [];
        $abilities = array_values(array_filter((array) ($input['sait'] ?? []), static fn (mixed $each): bool => \is_string($each) && \array_key_exists($each, KnownModel::ABILITIES)));

        if ([] !== $abilities) {
            $filters['sait'] = array_values(array_unique($abilities));
        }

        foreach (['q', 'fournisseur', 'type', 'etat', 'tri', 'sens'] as $key) {
            if (\is_string($input[$key] ?? null) && '' !== trim($input[$key])) {
                $filters[$key] = mb_substr(trim($input[$key]), 0, 100);
            }
        }

        return $filters;
    }

    public function document(Request $request): Response
    {
        $this->guard();
        $from = self::from($request);
        [$route, $tab] = self::SECTIONS[$from];

        if (!$request->isMethod('POST')) {
            $current = $this->screen->currentDocument();

            return $this->render('document', $tab, ['json' => null === $current ? "{\n}" : AdminScreen::json($current), 'note' => '', 'from' => $from, 'back' => $route]);
        }

        $this->checkToken($request);
        $json = $request->request->getString('document');
        $note = self::note($request->request->all());
        $again = static fn (array $faults): array => ['json' => $json, 'note' => $note ?? '', 'rejected' => $faults, 'from' => $from, 'back' => $route];

        try {
            $document = json_decode($json, true, 64, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return $this->render('document', $tab, $again([self::NOT_JSON]), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if (!\is_array($document) || array_is_list($document) && [] !== $document) {
            return $this->render('document', $tab, $again([self::NOT_OBJECT]), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        /* @var array<string, mixed> $document */
        return $this->save($document, $note, 'document', $again, $tab, $route);
    }

    public function versions(Request $request): Response
    {
        $this->guard();
        $from = self::from($request);

        return $this->render('versions', self::SECTIONS[$from][1], ['versions' => $this->screen->versions(), 'from' => $from, 'back' => self::SECTIONS[$from][0]]);
    }

    public function version(Request $request, string $id): Response
    {
        $this->guard();
        $version = $this->screen->version($id) ?? throw new NotFoundHttpException();
        $from = self::from($request);
        [$route, $tab] = self::SECTIONS[$from];

        if (!$request->isMethod('POST')) {
            return $this->render('version', $tab, [
                'from' => $from,
                'version' => AdminScreen::versionRow($version, $this->screen->isCurrent($version) ? $version : null),
                'json' => AdminScreen::json($version->document),
                'changes' => $this->screen->changesTo($version->document),
            ]);
        }

        $this->checkToken($request);
        $note = \sprintf('Retour aux réglages du %s.', $version->savedAt->format('d/m/Y à H:i'));
        $changes = $this->screen->changesTo($version->document);

        return $this->save($version->document, $note, 'version', static fn (array $faults): array => [
            'from' => $from,
            'version' => AdminScreen::versionRow($version, null),
            'json' => AdminScreen::json($version->document),
            'changes' => $changes,
            'rejected' => $faults,
        ], $tab, $route);
    }

    /**
     * La liste d'où l'on a ouvert un appel : ses filtres, sa vue et sa page, pour y revenir.
     *
     * @return array<string, string>
     */
    private static function listFilters(mixed $input): array
    {
        $filters = [];

        foreach (\is_array($input) ? ['usage', 'modele', 'compte', 'issue', 'jour', 'periode', 'reponse', 'vue', 'page'] : [] as $key) {
            if (\is_string($input[$key] ?? null) && '' !== trim($input[$key])) {
                $filters[$key] = mb_substr(trim($input[$key]), 0, 190);
            }
        }

        return $filters;
    }

    /**
     * La page de réglages d'où l'on ouvre les versions ou le document : son onglet reste marqué, et
     * l'on y revient.
     */
    private static function from(Request $request): string
    {
        $from = $request->query->getString('depuis');

        return \array_key_exists($from, self::SECTIONS) ? $from : 'models';
    }

    /**
     * Pose à chaque modèle que les réglages nomment une question d'un mot. Chaque essai se paie,
     * et s'écrit au journal comme un appel.
     */
    public function probe(Request $request): Response
    {
        $this->guard();
        $this->checkToken($request);
        $results = [];

        foreach ($this->screen->usedModels() as $model) {
            $started = hrtime(true);

            try {
                $reason = null === $this->probe ? 'la porte n\'est pas branchée' : $this->probe->probe($model);
            } catch (\Throwable $failure) {
                $reason = SecretMask::hideInFailure($failure->getMessage());
            }

            $results[] = ['model' => $model, 'reason' => $reason, 'duration' => number_format((hrtime(true) - $started) / 1e9, 1, ',', ' ').' s'];
        }

        return $this->render('catalog', 'models', $this->screen->catalogView([]) + ['probes' => $results]);
    }

    private function guard(): void
    {
        if (null === $this->twig || null === $this->tokens) {
            throw new \LogicException(self::missing(null !== $this->twig, null !== $this->tokens));
        }

        if (null === $this->role) {
            return;
        }

        if (null === $this->authorization) {
            throw new AccessDeniedHttpException(self::withoutSecurity($this->role));
        }

        if (!$this->authorization->isGranted($this->role)) {
            throw new AccessDeniedHttpException();
        }
    }

    private function checkToken(Request $request): void
    {
        if (null === $this->tokens || !$this->tokens->isTokenValid(new CsrfToken(self::TOKEN, $request->request->getString('_token')))) {
            throw new AccessDeniedHttpException(self::EXPIRED);
        }
    }

    /**
     * La partie de l'onglet « Outils et options » que l'adresse demande.
     */
    private static function part(Request $request): string
    {
        $part = 'synapse_admin_tools' === $request->attributes->getString('_route') ? 'outils' : $request->query->getString('partie');

        return \in_array($part, self::PARTS, true) ? $part : self::PARTS[0];
    }

    /**
     * @param array<string, mixed>                         $document
     * @param \Closure(list<string>): array<string, mixed> $again    ce que la page remontre quand les réglages sont refusés
     * @param array<string, string|list<string>>           $query    ce que l'adresse de retour garde de la demande
     */
    private function save(array $document, ?string $note, string $page, \Closure $again, string $tab, string $route, array $query = []): Response
    {
        try {
            $this->editor->save($document, $this->author(), $note);
        } catch (SettingsRejected $rejected) {
            return $this->render($page, $tab, $again($rejected->faults), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return new RedirectResponse($this->urls->generate($route, ['enregistre' => 1] + $query));
    }

    private function author(): string
    {
        $user = $this->tokenStorage?->getToken()?->getUser();

        return null === $user ? self::ANONYMOUS : $user->getUserIdentifier();
    }

    /**
     * @param array<string, mixed> $form
     */
    private static function note(array $form): ?string
    {
        $note = \is_string($form['note'] ?? null) ? trim($form['note']) : '';

        return '' === $note ? null : mb_substr($note, 0, 500);
    }

    /**
     * @param array<string, mixed> $context
     */
    private function render(string $template, string $tab, array $context, int $status = Response::HTTP_OK): Response
    {
        if (null === $this->twig || null === $this->tokens) {
            throw new \LogicException(self::missing(null !== $this->twig, null !== $this->tokens));
        }

        return new Response($this->twig->render('@Synapse/admin/'.$template.'.html.twig', $context + [
            'synapse_layout' => $this->layout,
            'synapse_tab' => $tab,
            'synapse_token' => $this->tokens->getToken(self::TOKEN)->getValue(),
        ]), $status);
    }
}
