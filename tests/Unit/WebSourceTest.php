<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit;

use ArnaudMoncondhuy\Synapse\Family;
use ArnaudMoncondhuy\Synapse\Gateway\FamilyDialect;
use ArnaudMoncondhuy\Synapse\WebSource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WebSourceTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function unsafe(): iterable
    {
        yield 'du code' => ['javascript:alert(1)'];
        yield 'des données' => ['data:text/html,<b>x</b>'];
        yield 'un fichier' => ['file:///etc/passwd'];
        yield 'des identifiants' => ['https://moi:secret@exemple.fr/'];
        yield 'la machine elle-même' => ['http://localhost:8080/admin'];
        yield 'un nom local' => ['https://imprimante.local/'];
        yield 'un nom interne' => ['https://base.internal/'];
        yield 'une adresse privée' => ['http://192.168.1.10/'];
        yield 'la boucle locale' => ['http://127.0.0.1/'];
        yield 'la boucle locale en IPv6' => ['http://[::1]/'];
        yield 'un nom sans point' => ['http://intranet/'];
        yield 'un espace' => ['https://exemple.fr/a b'];
        yield 'rien' => [''];
    }

    #[DataProvider('unsafe')]
    public function testAnAddressThatIsNotAPublicWebPageNeverBecomesASource(string $url): void
    {
        self::assertNull(WebSource::safe($url, 'Titre'));
    }

    public function testASourceKeepsItsTitleAsPlainTextAndFallsBackOnItsHost(): void
    {
        self::assertSame('Le temps & la pluie', WebSource::safe('https://meteo.exemple.fr/demain', "Le &lt;b&gt;temps&lt;/b&gt; &amp;\n la pluie")?->title, 'une balise déguisée ne revient pas');
        self::assertSame('Le temps & la pluie', WebSource::safe('https://meteo.exemple.fr/demain', '<b>Le temps</b> &amp; la pluie')?->title);
        self::assertSame('meteo.exemple.fr', WebSource::safe('https://meteo.exemple.fr/demain')?->title);
        self::assertSame(WebSource::TITLE_LENGTH, mb_strlen(WebSource::safe('https://exemple.fr/', str_repeat('é', 400))->title ?? ''));
    }

    public function testTheSourcesOfAnAnswerComeWithoutDoubleAndAtMostEight(): void
    {
        $sources = array_map(static fn (int $n): ?WebSource => WebSource::safe('https://exemple.fr/'.($n % 10)), range(1, 30));

        self::assertCount(WebSource::SHOWN, WebSource::distinct(array_values(array_filter($sources))));
        self::assertSame('https://exemple.fr/1', WebSource::distinct(array_values(array_filter($sources)))[0]->url);
    }

    public function testClaudeNamesItsSourcesInTheResultOfItsSearchAndOnlyTheSafeOnesRemain(): void
    {
        $raw = ['content' => [
            ['type' => 'text', 'text' => 'Il fera beau.'],
            ['type' => 'web_search_tool_result', 'content' => [
                ['type' => 'web_search_result', 'url' => 'https://meteo.exemple.fr/', 'title' => 'Météo'],
                ['type' => 'web_search_result', 'url' => 'javascript:alert(1)', 'title' => 'Piège'],
                ['type' => 'web_search_result', 'url' => 'https://meteo.exemple.fr/', 'title' => 'Météo encore'],
            ]],
        ]];

        $sources = FamilyDialect::sources(Family::Claude, $raw);

        self::assertSame([['url' => 'https://meteo.exemple.fr/', 'title' => 'Météo']], array_map(static fn (WebSource $source): array => $source->toArray(), $sources));
        self::assertSame([], FamilyDialect::sources(Family::Gemini, $raw), 'chaque famille lit sa propre forme');
    }

    public function testGeminiNamesItsSourcesInThePiecesThatGroundItsAnswer(): void
    {
        $raw = ['candidates' => [['groundingMetadata' => ['groundingChunks' => [
            ['web' => ['uri' => 'https://vertexaisearch.cloud.google.com/grounding-api-redirect/abc', 'title' => 'meteo.fr']],
            ['web' => ['uri' => 'http://10.0.0.1/', 'title' => 'Privé']],
        ]]]]];

        self::assertSame(['meteo.fr'], array_map(static fn (WebSource $source): string => $source->title, FamilyDialect::sources(Family::Gemini, $raw)));
        self::assertSame([], FamilyDialect::sources(Family::Gemini, null));
    }

    public function testAKeptSourceIsReadAgainOnlyWhileItIsStillSafe(): void
    {
        self::assertSame('Météo', WebSource::fromArray(['url' => 'https://meteo.exemple.fr/', 'title' => 'Météo'])?->title);
        self::assertNull(WebSource::fromArray(['url' => 'javascript:alert(1)', 'title' => 'Piège']));
        self::assertNull(WebSource::fromArray('https://meteo.exemple.fr/'));
    }
}
