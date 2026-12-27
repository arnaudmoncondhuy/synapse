<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Agent;

use ArnaudMoncondhuy\Synapse\ActingAccount;
use ArnaudMoncondhuy\Synapse\Brief;
use ArnaudMoncondhuy\Synapse\CallContext;
use ArnaudMoncondhuy\Synapse\Capability;
use ArnaudMoncondhuy\Synapse\CeilingReached;
use ArnaudMoncondhuy\Synapse\Gateway\Gateway;
use ArnaudMoncondhuy\Synapse\ModelUnavailable;
use ArnaudMoncondhuy\Synapse\NoSettings;
use ArnaudMoncondhuy\Synapse\PrivateNames;
use ArnaudMoncondhuy\Synapse\Protection;
use ArnaudMoncondhuy\Synapse\Protections;
use ArnaudMoncondhuy\Synapse\PublicText;
use ArnaudMoncondhuy\Synapse\Purpose;
use ArnaudMoncondhuy\Synapse\ResearchFinding;
use ArnaudMoncondhuy\Synapse\WebSource;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\PlatformOptions;
use Symfony\AI\Platform\Result\MultiPartResult;
use Symfony\AI\Platform\Result\ObjectResult;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\TokenUsage\TokenUsageInterface;

/**
 * Cherche sur internet une information publique, par un appel qui ne reçoit que ce qu'il faut
 * trouver et la recherche proposée : ni fil, ni consigne de l'application, ni ce qu'elle sait de
 * la personne.
 *
 * La question et la recherche passent d'abord {@see PublicText} avec les noms privés du compte
 * ({@see PrivateNames}) : un mot qui n'est pas public refuse la recherche, avec sa raison, avant
 * que rien ne parte. Le résumé ne garde que ce que les pages disent ; il est jeté quand il ferait
 * appeler, écrire ou aller quelque part, et quand le moteur n'a rendu aucune page. Seules des
 * pages que le moteur a vraiment rendues restent. Les réglages peuvent laisser partir les mots privés
 * ({@see Protection::PrivateSearch}), jamais un secret, un courriel, un lien ni un téléphone, et
 * garder un résumé qui porte un contact ({@see Protection::Contacts}).
 *
 * L'application peut ajouter à la consigne une phrase sur la façon de s'adresser à la personne
 * (`synapse.web_research.manner`) ; l'appelant d'une recherche, jamais.
 */
final readonly class WebResearch
{
    /** Le nom de l'outil qui demande une recherche pendant une réponse de l'assistant. */
    public const string TOOL = 'search_web';

    public const int SEARCHES = 3;

    public const int SOURCES = 3;

    public const int QUESTION_LENGTH = 300;

    public const int QUERY_LENGTH = 120;

    public const int SUMMARY_LENGTH = 600;

    /** De quoi réfléchir et chercher avant d'écrire le résumé, sous le même plafond. */
    public const int MAX_TOKENS = 4000;

    public const string REFUSED_PRIVATE = '%s porte des mots qui ne sont pas publics (un nom qui désigne la personne, une adresse, un numéro, un lien, une date complète ou un secret) : rien n\'est parti.';

    public const string REFUSED_CONTACT = '%s porte un secret, un courriel, un lien ou un numéro de téléphone : rien n\'est parti.';

    /** Ce que l'outil de recherche dit au modèle des mots à chercher, dans sa description. */
    public const string PUBLIC_WORDS = 'n\'y mets jamais le nom de la personne ni de ses proches, son adresse, un numéro, un lien, une date complète ni rien de privé, seulement des mots publics.';

    /** Ce qu'il en dit quand les réglages laissent les mots privés dans une recherche. */
    public const string PRIVATE_WORDS = 'ils peuvent porter un nom, un lieu ou une date, jamais un secret, un courriel, un lien ni un numéro de téléphone.';

    private const array SCHEMA = [
        'type' => 'object',
        'properties' => [
            'summary' => ['type' => ['string', 'null']],
            'sources' => ['type' => 'array', 'items' => ['type' => 'string']],
        ],
        'required' => ['summary', 'sources'],
        'additionalProperties' => false,
    ];

    public function __construct(
        private Gateway $gateway,
        private ?PrivateNames $privateNames = null,
        private ?string $manner = null,
        private ?ActingAccount $acting = null,
        private Brief $brief = new Brief(),
        private ?Protections $protections = null,
    ) {
    }

    /**
     * @param string $question ce qu'il faut trouver, en une phrase
     * @param string $query    les mots à donner au moteur
     * @param int    $searches le plus de recherches permises, chacune payée (borne tenue chez Claude)
     *
     * @throws CeilingReached   quand un plafond est atteint ; rien n'est parti
     * @throws NoSettings       quand aucun réglage ne dit quel modèle sert l'usage
     * @throws ModelUnavailable quand aucun modèle n'a pu chercher
     */
    public function find(Purpose $purpose, string $question, string $query, CallContext $context = new CallContext(), int $searches = self::SEARCHES): ResearchFinding
    {
        $context = $context->actingFor($this->acting);
        $question = self::oneLine($question);
        $query = self::oneLine($query);

        if ('' === $question || '' === $query) {
            return ResearchFinding::refused('Il faut dire ce qu\'il faut trouver et les mots à chercher.');
        }

        if (mb_strlen($question) > self::QUESTION_LENGTH || mb_strlen($query) > self::QUERY_LENGTH) {
            return ResearchFinding::refused(\sprintf('La question tient en %d caractères au plus, la recherche en %d.', self::QUESTION_LENGTH, self::QUERY_LENGTH));
        }

        $publicOnly = $this->protections?->active(Protection::PrivateSearch) ?? true;
        $private = $publicOnly ? $this->privateNames?->of($context) ?? [] : [];

        foreach (['La question' => $question, 'La recherche' => $query] as $what => $text) {
            if (!($publicOnly ? PublicText::allows($text, $private) : PublicText::allowsPrivateWords($text))) {
                return ResearchFinding::refused(\sprintf($publicOnly ? self::REFUSED_PRIVATE : self::REFUSED_CONTACT, $what));
            }
        }

        $result = $this->gateway->ask(
            $purpose,
            new MessageBag(Message::forSystem($this->brief->own('Consigne de la recherche', ResearchFinding::INSTRUCTION.(null === $this->manner || '' === trim($this->manner) ? '' : "\n".trim($this->manner)))), Message::ofUser($this->brief->own('La question et les mots cherchés', $question."\n\n".$query))),
            [
                PlatformOptions::MAX_OUTPUT_TOKENS => self::MAX_TOKENS,
                'response_format' => ['type' => 'json_schema', 'json_schema' => ['name' => 'research', 'schema' => self::SCHEMA, 'strict' => true]],
                Gateway::MAX_SEARCHES => max(1, $searches),
            ],
            $context->forOwnRole(),
            [Capability::WebSearch],
        );

        $metadata = $result->getMetadata();
        $found = array_values(array_filter((array) $metadata->get(Gateway::FOUND, []), static fn (mixed $page): bool => $page instanceof WebSource));
        $searched = array_values(array_filter((array) $metadata->get(Gateway::SEARCHED, []), \is_string(...)));
        $answer = self::answerOf($result);
        $summary = \is_string($answer['summary'] ?? null) ? self::oneLine($answer['summary']) : '';
        $usage = $metadata->get('token_usage');
        $model = $metadata->get(Gateway::ANSWERED_BY);
        $thrownAway = ($this->protections?->active(Protection::Contacts) ?? true) && PublicText::asksToContact($summary);

        return new ResearchFinding(
            '' === $summary || [] === $found || $thrownAway ? null : self::shortened($summary),
            self::cited($answer['sources'] ?? null, $found),
            $searched,
            \is_string($model) ? $model : '',
            $usage instanceof TokenUsageInterface ? $usage->getPromptTokens() ?? 0 : 0,
            $usage instanceof TokenUsageInterface ? $usage->getCachedTokens() ?? 0 : 0,
            $usage instanceof TokenUsageInterface ? ($usage->getCompletionTokens() ?? 0) + ($usage->getThinkingTokens() ?? 0) : 0,
        );
    }

    /**
     * Les pages citées que le moteur a rendues, sans double, dans l'ordre de la réponse : une
     * adresse inventée ne reste pas. Quand aucune page citée n'est de celles-là, les premières pages
     * rendues.
     *
     * @param list<WebSource> $found
     *
     * @return list<WebSource>
     */
    private static function cited(mixed $urls, array $found): array
    {
        $pages = [];

        foreach ($found as $page) {
            $pages[self::key($page->url)] ??= $page;
        }

        $cited = [];

        foreach (\is_array($urls) ? $urls : [] as $url) {
            if (\is_string($url) && isset($pages[self::key($url)])) {
                $cited[self::key($url)] = $pages[self::key($url)];
            }
        }

        // Gemini rend ses pages sous une adresse de renvoi, que le modèle ne cite jamais telle quelle.
        return \array_slice([] === $cited ? array_values($pages) : array_values($cited), 0, self::SOURCES);
    }

    /** La même page, écrite avec ou sans barre finale ni ancre. */
    private static function key(string $url): string
    {
        return rtrim(explode('#', trim($url), 2)[0], '/');
    }

    /**
     * @return array<mixed>
     */
    private static function answerOf(ResultInterface $result): array
    {
        if ($result instanceof ObjectResult) {
            $content = $result->getContent();

            return \is_array($content) ? $content : [];
        }

        $texts = [];

        foreach ($result instanceof MultiPartResult ? $result->getContent() : [$result] as $part) {
            if ($part instanceof ObjectResult && \is_array($part->getContent())) {
                return $part->getContent();
            }

            if ($part instanceof TextResult) {
                $texts[] = $part->getContent();
            }
        }

        foreach ([...array_reverse($texts), implode('', $texts)] as $text) {
            $decoded = json_decode(trim((string) preg_replace('/^```[a-z]*\n?|```$/m', '', trim($text))), true);

            if (\is_array($decoded)) {
                return $decoded;
            }
        }

        return [];
    }

    private static function oneLine(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /** Un résumé trop long se coupe entre deux mots, et le dit par des points de suspension. */
    private static function shortened(string $summary): string
    {
        if (mb_strlen($summary) <= self::SUMMARY_LENGTH) {
            return $summary;
        }

        $cut = mb_substr($summary, 0, self::SUMMARY_LENGTH);
        $space = mb_strrpos($cut, ' ');

        return rtrim(false === $space ? $cut : mb_substr($cut, 0, $space), ' ,;:.(«').'…';
    }
}
