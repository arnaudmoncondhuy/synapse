<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Agent;

use ArnaudMoncondhuy\Synapse\Fence;
use ArnaudMoncondhuy\Synapse\LendsRights;
use ArnaudMoncondhuy\Synapse\ToolAccess;
use ArnaudMoncondhuy\Synapse\WebSource;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Agent\Toolbox\ToolResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Tool\ExecutionReference;
use Symfony\AI\Platform\Tool\Tool;
use Symfony\AI\Platform\Tool\ToolEffectHints;

/**
 * Les seuls outils de l'assistant de lecture ({@see PageReader}) : toucher, faire défiler, revenir au
 * départ. Aucun ne reçoit d'adresse : un élément se désigne par son numéro, et seuls s'ouvrent la page
 * de départ et les liens des pages déjà lues.
 *
 * Les numéros continuent d'une page à l'autre : celui d'une page passée ne désigne jamais un élément
 * de la page affichée. Un lien d'une page passée s'ouvre par son adresse.
 *
 * @internal
 */
final class PageToolbox implements LendsRights, ToolAccess, ToolboxInterface
{
    public const string TOUCH = 'touch';

    public const string SCROLL = 'scroll';

    public const string RESTART = 'restart';

    public const string NO_MORE = 'Tu ne peux plus rien toucher : réponds maintenant, avec ce que tu as lu.';

    public const string LAST = 'C\'était la dernière page : réponds maintenant, avec ce que tu as lu.';

    /** L'étape d'une page qu'un site ne donne pas à un visiteur automatique. */
    public const string REFUSED = 'Ce site refuse les visites automatiques';

    /** @var list<string> ce qui a été fait, en mots simples */
    public private(set) array $steps = [];

    /** L'adresse, le titre et l'image, en base64, de la dernière page qui s'est laissé lire. */
    public private(set) string $address;

    public private(set) string $title = '';

    public private(set) ?string $image = null;

    /** @var array<int, array{label: string, url: ?string}> les éléments de toutes les pages lues */
    private array $elements = [];

    /** Le numéro qui précède le premier élément de la page affichée. */
    private int $before = 0;

    private int $done = 0;

    /**
     * @param int                    $actions combien de fois un outil peut servir
     * @param \Closure(string): void $say     dit une étape à la personne, au moment où elle commence
     */
    public function __construct(
        private readonly BrowserSession $session,
        private readonly string $start,
        private readonly int $actions,
        private readonly \Closure $say,
    ) {
        $this->address = $start;
    }

    public function getTools(): array
    {
        return [
            self::tool(self::TOUCH, 'Touche l\'élément annoncé par ⟦numéro⟧ et rend la page qui suit. Le lien d\'une page déjà lue s\'ouvre aussi.', ['number' => ['type' => 'integer', 'description' => 'Le numéro de l\'élément.']]),
            self::tool(self::SCROLL, 'Fait défiler la page : « down » lit la suite, « up » remonte.', ['direction' => ['type' => 'string', 'description' => 'Le sens.', 'enum' => ['down', 'up']]]),
            self::tool(self::RESTART, 'Rouvre la page de départ.'),
        ];
    }

    public function execute(ToolCall $toolCall): ToolResult
    {
        return new ToolResult($toolCall, match ($toolCall->getName()) {
            self::TOUCH => $this->touch($toolCall->getArguments()['number'] ?? null),
            self::SCROLL => 'up' === ($toolCall->getArguments()['direction'] ?? null)
                ? $this->act('Remonte dans la page', ['scroll' => 'up'])
                : $this->act('Lit la suite de la page', ['scroll' => 'down']),
            default => $this->act('Revient à la page de départ', ['open' => $this->start]),
        });
    }

    public function allows(string $tool, string $class): bool
    {
        return true;
    }

    public function allowsFor(string $account, string $tool, string $class): bool
    {
        return true;
    }

    /**
     * L'étape qui ouvre cette adresse, telle que la personne la lit.
     */
    public static function opening(string $address): string
    {
        return 'Ouvre '.self::site($address);
    }

    /**
     * Le nom du site d'une adresse, sans « www ».
     */
    public static function site(string $address): string
    {
        return (string) preg_replace('/^www\./i', '', (string) parse_url($address, \PHP_URL_HOST));
    }

    /**
     * La page que le navigateur vient de rendre, telle que l'assistant de lecture la lit.
     *
     * @param array<mixed> $answer
     */
    public function page(array $answer): OutsideText|string
    {
        if (self::refuses($answer)) {
            $this->steps[] = self::REFUSED;

            return self::REFUSED.' : n\'insiste pas, et dis-le si la réponse était là.';
        }

        $this->before = \count($this->elements);
        $this->address = WebSource::safe(self::text($answer['url'] ?? null))->url ?? $this->start;
        $this->title = self::text($answer['title'] ?? null);
        $this->image = \is_string($answer['image'] ?? null) ? $answer['image'] : null;

        if ([] === $this->steps) {
            $this->steps[] = self::opening($this->address);
        }

        $checked = [];

        foreach (\is_array($answer['elements'] ?? null) ? $answer['elements'] : [] as $element) {
            $element = \is_array($element) ? $element : [];
            $number = \count($this->elements) + 1;
            $this->elements[$number] = ['label' => self::text($element['label'] ?? null), 'url' => \is_string($element['url'] ?? null) ? $element['url'] : null];
            $checked[$number] = true === ($element['checked'] ?? null);
        }

        $numbered = fn (string $text): string => (string) preg_replace_callback('/⟦(\d+)⟧/u', function (array $mark) use ($checked): string {
            $number = $this->before + (int) $mark[1];

            return '⟦'.$number.(($checked[$number] ?? false) ? ' coché' : '').'⟧';
        }, $text);
        $floating = self::text($answer['floating'] ?? null);

        return new OutsideText(
            'Titre : '.$this->title."\nAdresse : ".$this->address."\n\n"
                .('' === $floating ? '' : "⟦par-dessus la page⟧\n".$numbered($floating)."\n⟦la page⟧\n")
                .$numbered(self::text($answer['text'] ?? null)),
            implode(' ', array_filter([
                'Voici la page affichée.',
                true === ($answer['more'] ?? null) ? 'Son texte continue : « scroll » lit la suite.' : '',
                false === ($answer['complete'] ?? null) ? 'Elle n\'a pas fini d\'arriver.' : '',
                $this->done > 0 && $this->done >= $this->actions ? self::LAST : '',
            ])),
            contacts: true,
        );
    }

    /**
     * Si le site de cette page refuse le navigateur.
     *
     * @param array<mixed> $answer
     */
    public static function refuses(array $answer): bool
    {
        return true === ($answer['refused'] ?? null);
    }

    private function touch(mixed $number): OutsideText|string
    {
        $number = is_numeric($number) ? (int) $number : 0;
        $element = $this->elements[$number] ?? null;

        if (null === $element) {
            return 'Pas fait : aucun élément ne porte ce numéro.';
        }

        $step = '' === $element['label'] ? 'Touche un élément sans nom' : 'Choisit « '.mb_strimwidth(Fence::name($element['label']), 0, 60, '…').' »';

        if ($number > $this->before) {
            return $this->act($step, ['touch' => $number - $this->before]);
        }

        $link = WebSource::safe($element['url'] ?? '');

        return null === $link ? 'Pas fait : cet élément n\'est plus affiché. Touche un élément de la dernière page.' : $this->act($step, ['open' => $link->url]);
    }

    /**
     * @param array{open: string}|array{touch: int}|array{scroll: 'down'|'up'} $request
     */
    private function act(string $step, array $request): OutsideText|string
    {
        if ($this->done >= $this->actions) {
            return self::NO_MORE;
        }

        ++$this->done;
        $this->steps[] = $step;
        ($this->say)($step);

        try {
            $answer = $this->session->ask($request);
        } catch (PageNotRead) {
            $answer = ['error' => 'Le navigateur ne répond plus.', 'closed' => true];
        }

        if (!\is_string($answer['error'] ?? null)) {
            return $this->page($answer);
        }

        return $this->session->closed ? $answer['error'].' Réponds maintenant, avec ce que tu as lu.' : 'Pas fait : '.$answer['error'];
    }

    /**
     * @param array<string, array{type: string, description: string, enum?: list<string>}> $fields
     */
    private static function tool(string $name, string $description, array $fields = []): Tool
    {
        return new Tool(
            new ExecutionReference(self::class, 'execute'),
            $name,
            $description,
            [] === $fields ? null : ['type' => 'object', 'properties' => $fields, 'required' => array_keys($fields), 'additionalProperties' => false],
            effectHints: new ToolEffectHints(readOnlyHint: true, destructiveHint: false, openWorldHint: true),
        );
    }

    private static function text(mixed $value): string
    {
        return \is_string($value) ? $value : '';
    }
}
