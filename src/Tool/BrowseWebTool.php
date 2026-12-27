<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tool;

use ArnaudMoncondhuy\Synapse\Agent\Labeled;
use ArnaudMoncondhuy\Synapse\Agent\LeavesNoTrace;
use ArnaudMoncondhuy\Synapse\Agent\NeedsFeature;
use ArnaudMoncondhuy\Synapse\Agent\PageNotRead;
use ArnaudMoncondhuy\Synapse\Agent\PageReader;
use ArnaudMoncondhuy\Synapse\Agent\PersonQuestion;
use ArnaudMoncondhuy\Synapse\Agent\ReadPage;
use ArnaudMoncondhuy\Synapse\Agent\RunScope;
use ArnaudMoncondhuy\Synapse\Agent\WebBrowser;
use ArnaudMoncondhuy\Synapse\Agent\WebResearch;
use ArnaudMoncondhuy\Synapse\CallContext;
use ArnaudMoncondhuy\Synapse\CeilingReached;
use ArnaudMoncondhuy\Synapse\ConversationMessage;
use ArnaudMoncondhuy\Synapse\Conversations;
use ArnaudMoncondhuy\Synapse\Feature;
use ArnaudMoncondhuy\Synapse\Fence;
use ArnaudMoncondhuy\Synapse\Gateway\FoundSources;
use ArnaudMoncondhuy\Synapse\MessageRole;
use ArnaudMoncondhuy\Synapse\Purpose;
use ArnaudMoncondhuy\Synapse\ToolPermission;
use ArnaudMoncondhuy\Synapse\ToolStep;
use ArnaudMoncondhuy\Synapse\WebSource;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;
use Symfony\AI\Platform\Tool\ToolEffectHints;

/**
 * Fait lire une vraie page web par un assistant à part ({@see PageReader}).
 *
 * L'adresse ne s'invente pas : c'est, au caractère près, celle d'une page trouvée par cette réponse,
 * d'une page que la conversation cite déjà, ou d'un message de la personne. Un choix proposé par
 * `ask_person` et repris tel quel n'en est pas un : l'assistant en a écrit les mots.
 */
#[ToolPermission(ToolPermission::ANYONE)]
#[AsTool(WebBrowser::TOOL, 'Fait ouvrir une vraie page web, telle qu\'elle s\'affiche maintenant, par un assistant de lecture qui y choisit un jour, un onglet ou une fiche, et te rend ce qu\'il a lu. La recherche trouve une page, cet outil la vérifie : sers-t\'en quand la réponse dépend de ce que la page montre aujourd\'hui (des séances, un horaire du jour, un prix, une disponibilité), pas pour ce que la recherche dit déjà clairement. Il lit seulement : ni achat, ni réservation, ni connexion. `address` : l\'adresse entière, recopiée telle quelle d\'une page trouvée pendant cette réponse, d\'une source déjà citée ou d\'un message de la personne. `question` : tout ce qu\'il faut trouver (quoi, où, quel jour), en une phrase complète : l\'assistant de lecture ne sait rien d\'autre de la conversation, mais connaît la date (« aujourd\'hui », « samedi »). Seules l\'adresse et la question partent ; pour la question, '.WebResearch::PUBLIC_WORDS, effectHints: new ToolEffectHints(readOnlyHint: true, destructiveHint: false, openWorldHint: true))]
#[ToolStep(WebBrowser::STEP)]
final readonly class BrowseWebTool implements LeavesNoTrace, Labeled, NeedsFeature
{
    public const string UNKNOWN = 'cette adresse ne vient ni d\'une recherche de cette réponse, ni d\'une source déjà citée, ni d\'un message de la personne. Cherche d\'abord la page, puis recopie son adresse telle quelle.';

    /** Ce qui entoure une adresse dans une phrase sans en faire partie. */
    private const string AROUND = '.,;:!?\'"()[]{}<>«»“”‘’*_`…';

    public static function label(): string
    {
        return 'Lire une page web';
    }

    public static function feature(): Feature
    {
        return Feature::BrowseWeb;
    }

    public function __construct(
        private PageReader $reader,
        private Purpose $purpose,
        private Conversations $conversations,
        private FoundSources $found,
        private RunScope $scope,
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * @param string $address  l'adresse entière de la page de départ
     * @param string $question ce qu'il faut trouver, en une phrase complète
     */
    public function __invoke(string $address, string $question): ReadPage
    {
        $context = $this->scope->context() ?? new CallContext();
        $address = trim($address);

        if (!\in_array(self::plain($address), $this->known($context), true)) {
            throw new PageNotRead(self::UNKNOWN);
        }

        try {
            $page = $this->reader->read($this->purpose, $question, $address, $context);
        } catch (PageNotRead $failure) {
            throw $failure;
        } catch (CeilingReached) {
            throw new PageNotRead('un plafond de dépense est atteint. Réponds sans, et dis que la page n\'a pas pu être vérifiée.');
        } catch (\Throwable $failure) {
            $this->logger->warning('La lecture d\'une page a échoué : {error}.', ['error' => $failure::class]);

            throw new PageNotRead('l\'assistant de lecture n\'a pas répondu. Réponds sans, et dis que la page n\'a pas pu être vérifiée.');
        }

        $source = '' === $page->report ? null : WebSource::safe($page->address, $page->title);

        if (null !== $context->run && null !== $source) {
            $this->found->add($context->run, [$source]);
        }

        return $page;
    }

    /**
     * Les adresses que la réponse peut faire ouvrir.
     *
     * @return list<string>
     */
    private function known(CallContext $context): array
    {
        $offered = [];
        $known = null === $context->run ? [] : $this->found->addresses($context->run);

        foreach (null === $context->conversation ? [] : $this->conversations->messages($context->conversation, 0, false) as $message) {
            $call = \is_array($message->content['call'] ?? null) ? $message->content['call'] : [];

            if (MessageRole::Tool === $message->role && PersonQuestion::TOOL === ($call['name'] ?? null)) {
                $offered = PersonQuestion::choicesOf(\is_array($call['arguments'] ?? null) ? $call['arguments']['choices'] ?? null : null);
            }

            $known = [...$known, ...match ($message->role) {
                MessageRole::User => self::repeats($message->text, $offered) ? [] : self::written($message->text),
                MessageRole::Assistant => array_map(static fn (mixed $source): mixed => \is_array($source) ? $source['url'] ?? null : null, \is_array($message->content['sources'] ?? null) ? array_values($message->content['sources']) : []),
                MessageRole::Tool => [\is_array($message->content[ConversationMessage::PAGE] ?? null) ? $message->content[ConversationMessage::PAGE]['url'] ?? null : null],
            }];

            if (MessageRole::User === $message->role) {
                $offered = [];
            }
        }

        return array_map(self::plain(...), array_values(array_filter($known, \is_string(...))));
    }

    /**
     * Si le message n'est que l'un des choix proposés, aux blancs près.
     *
     * @param list<string> $offered
     */
    private static function repeats(string $text, array $offered): bool
    {
        $squeezed = static fn (string $words): string => mb_trim((string) preg_replace('/\s+/u', ' ', $words));

        return \in_array($squeezed(Fence::without($text, ' ')), array_map($squeezed, $offered), true);
    }

    /**
     * Les adresses qu'une personne a écrites. Celle qui commence par son domaine vaut avec « https:// »
     * comme avec « http:// ».
     *
     * @return list<string>
     */
    private static function written(string $text): array
    {
        $written = [];

        foreach (preg_split('/[\s<>"«»“”]+/u', Fence::without($text, ' '), -1, \PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            foreach ([$word, mb_trim($word, self::AROUND)] as $address) {
                $written = [...$written, ...match (true) {
                    1 === preg_match('~^https?://~i', $address) => [$address],
                    1 === preg_match('~^[\p{L}\p{N}-]+(?:\.[\p{L}\p{N}-]+)+(?:[/?#:]|$)~u', $address) => ['https://'.$address, 'http://'.$address],
                    default => [],
                }];
            }
        }

        return $written;
    }

    /**
     * L'adresse, son protocole et son domaine en minuscules, et sans la barre qui suit un domaine seul :
     * deux écritures de la même adresse, jamais deux adresses.
     */
    private static function plain(string $address): string
    {
        return 1 === preg_match('~^(https?://[^/?#]+)(.*)$~isu', $address, $parts) ? mb_strtolower($parts[1]).('/' === $parts[2] ? '' : $parts[2]) : $address;
    }
}
