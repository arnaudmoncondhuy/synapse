<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit\Bridge;

use ArnaudMoncondhuy\Synapse\Bridge\Google\KeyedVertexPlatforms;
use ArnaudMoncondhuy\Synapse\Bridge\Google\VertexEmbeddings;
use ArnaudMoncondhuy\Synapse\Bridge\Ovh\KeyedOvhPlatform;
use ArnaudMoncondhuy\Synapse\Bridge\Ovh\OvhPlatform;
use ArnaudMoncondhuy\Synapse\Editing\SettingsSchema;
use ArnaudMoncondhuy\Synapse\Gateway\Ceilings;
use ArnaudMoncondhuy\Synapse\Gateway\Gateway;
use ArnaudMoncondhuy\Synapse\MissingProviderKey;
use ArnaudMoncondhuy\Synapse\ModelUnavailable;
use ArnaudMoncondhuy\Synapse\ProviderKeys;
use ArnaudMoncondhuy\Synapse\SettingsVersion;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryCallLog;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryModelRests;
use ArnaudMoncondhuy\Synapse\Testing\InMemorySettingsStore;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\HeardLogs;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\ScriptedCredentials;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\StoredKeys;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\TestPurpose;
use Google\Auth\FetchAuthTokenInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;

/**
 * Les clés que l'application donne elle-même, au moment de chaque appel.
 */
final class ProviderKeysTest extends TestCase
{
    private const string OVH = 'synapse.platform.ovh';

    private const string VERTEX = 'synapse.platform.vertexai';

    private static ?string $rsa = null;

    /** @var list<array{url: string, bearer: string}> */
    private array $sent = [];

    /** @var list<string> les comptes de service dont un jeton a été demandé */
    private array $accounts = [];

    private InMemoryCallLog $log;

    private HeardLogs $heard;

    protected function setUp(): void
    {
        $this->log = new InMemoryCallLog();
        $this->heard = new HeardLogs();
    }

    public function testAKeyChangedByTheApplicationServesTheNextCallWithoutRestarting(): void
    {
        $gateway = $this->gateway();
        StoredKeys::hold([self::OVH => 'premiere-cle']);
        $this->ask($gateway);
        $this->ask($gateway);
        StoredKeys::$keys[self::OVH] = "seconde-cle\n";
        $this->ask($gateway);

        self::assertSame(['premiere-cle', 'premiere-cle', 'seconde-cle'], array_column($this->sent, 'bearer'));
        self::assertSame([self::OVH, self::OVH, self::OVH], StoredKeys::$asked, 'la clé se demande à chaque appel, une fois');
    }

    public function testTheTokenOfGoogleDoesNotOutliveTheKeyItCameFrom(): void
    {
        $gateway = $this->gateway('vertex');
        StoredKeys::hold([self::VERTEX => self::account('premier')]);
        $this->ask($gateway);
        $this->ask($gateway);
        StoredKeys::$keys[self::VERTEX] = self::account('second');
        $this->ask($gateway);

        self::assertSame(['jeton-de-premier', 'jeton-de-premier', 'jeton-de-second'], array_column($this->sent, 'bearer'));
        self::assertSame(['premier', 'second'], $this->accounts, 'le jeton d\'une clé inchangée ressert');
        self::assertStringContainsString('/projects/premier/locations/eu/', $this->sent[0]['url']);
        self::assertStringContainsString('/projects/second/locations/eu/', $this->sent[2]['url']);
    }

    public function testTheProjectOfTheConfigurationWinsOverTheOneOfTheKey(): void
    {
        StoredKeys::hold([self::VERTEX => self::account('premier')]);
        $this->ask($this->gateway('vertex', project: 'atelier'));

        self::assertStringContainsString('/projects/atelier/locations/eu/', $this->sent[0]['url']);
    }

    public function testAKeyRemovedByTheApplicationNoLongerServes(): void
    {
        $gateway = $this->gateway();
        StoredKeys::hold([self::OVH => 'premiere-cle']);
        $this->ask($gateway);
        StoredKeys::$keys = [];

        self::assertInstanceOf(MissingProviderKey::class, $this->failureOf($gateway)->getPrevious());
        self::assertCount(1, $this->sent);
    }

    public function testAKeyGivenAfterSeveralCallsWithoutItServesAtOnce(): void
    {
        $rests = new InMemoryModelRests();
        $gateway = $this->gateway('ovh', ['vertex'], rests: $rests);
        StoredKeys::hold([self::VERTEX => self::account('premier')]);

        for ($call = 0; $call < 5; ++$call) {
            $this->ask($gateway);
        }

        StoredKeys::$keys[self::OVH] = 'premiere-cle';
        $this->ask($gateway);

        self::assertSame('premiere-cle', $this->sent[5]['bearer']);
        self::assertSame([], $rests->all());
    }

    public function testAMissingKeyLetsTheModelOfAnotherPlatformServe(): void
    {
        StoredKeys::hold([self::VERTEX => self::account('premier')]);
        $this->ask($this->gateway('ovh', ['vertex']));

        self::assertStringContainsString('googleapis.com', $this->sent[0]['url']);
        self::assertSame(['denied', null], [$this->log->records()[0]->error, $this->log->records()[1]->error]);
    }

    /**
     * @param array<string, ?string> $keys
     */
    #[DataProvider('unusable')]
    public function testAKeyThatIsMissingOrUnusableIsSaidClearlyAndNeverShown(string $model, array $keys, string $said, bool $broken = false): void
    {
        StoredKeys::hold($keys, $broken);
        $gateway = $this->gateway($model);
        $failure = $this->failureOf($gateway);

        self::assertStringContainsString($said, $failure->getMessage());
        self::assertInstanceOf(MissingProviderKey::class, $failure->getPrevious());
        self::assertNull($failure->getPrevious()->getPrevious());
        self::assertSame([], $this->sent);
        $probed = (string) $gateway->probe($model);
        self::assertStringContainsString(mb_substr($said, 0, 40), $probed);

        $everything = $failure.$probed.implode('', $this->heard->lines).json_encode($this->log->records()).self::heldBy($failure->getPrevious());
        self::assertStringNotContainsString('SECRET', $everything);
    }

    /**
     * @return iterable<string, array{0: string, 1: array<string, ?string>, 2: string, 3?: bool}>
     */
    public static function unusable(): iterable
    {
        $partial = static fn (array $changed): array => [self::VERTEX => (string) json_encode(array_filter(array_replace(['client_email' => 'a@b.test', 'private_key' => 'SECRET', 'project_id' => 'atelier'], $changed)))];

        yield 'OVH, aucune' => ['ovh', [], 'La clé de « synapse.platform.ovh » manque'];
        yield 'OVH, vide' => ['ovh', [self::OVH => " \n"], 'La clé de « synapse.platform.ovh » manque'];
        yield 'OVH, collée avec autre chose' => ['ovh', [self::OVH => 'SECRET cle'], 'La clé de « synapse.platform.ovh » ne peut pas servir'];
        yield 'OVH, rangement en panne' => ['ovh', [self::OVH => 'SECRET'], 'La clé de « synapse.platform.ovh » n\'a pas pu être lue (DomainException)', true];
        yield 'Vertex, aucune' => ['vertex', [], 'La clé de « synapse.platform.vertexai » manque'];
        yield 'Vertex, pas du JSON' => ['vertex', [self::VERTEX => '{"private_key": "SECRET'], 'La clé de « synapse.platform.vertexai » ne peut pas servir : ce n\'est pas le texte JSON d\'un compte de service'];
        yield 'Vertex, sans compte' => ['vertex', $partial(['client_email' => null]), 'il y manque « client_email »'];
        yield 'Vertex, sans projet' => ['vertex', $partial(['project_id' => null]), 'il y manque « project_id »'];
        yield 'Vertex, clé privée abîmée' => ['vertex', $partial(['private_key' => '-----BEGIN PRIVATE KEY----- SECRET']), 'sa « private_key » ne se lit pas'];
        $signed = static fn (array $changed): array => [self::VERTEX => (string) json_encode(array_replace((array) json_decode(self::account('atelier'), true), $changed))];

        yield 'Vertex, clé privée qui nomme un fichier' => ['vertex', $partial(['private_key' => 'file:///SECRET.pem']), 'sa « private_key » n\'est pas un texte PEM'];
        yield 'Vertex, clé trop courte' => ['vertex', $signed(['private_key' => self::pem(1024)]), 'sa « private_key » n\'est pas une clé RSA d\'au moins 2048 bits'];
        yield 'Vertex, numéro de clé qui n\'est pas un texte' => ['vertex', $signed(['private_key_id' => ['SECRET']]), '« private_key_id » n\'y est pas un texte'];
        yield 'Vertex, projet qui change l\'adresse' => ['vertex', $signed(['project_id' => 'SECRET/../autre']), 'son « project_id » n\'est pas le nom d\'un projet'];
        yield 'Vertex, projet qui remonte l\'adresse' => ['vertex', $signed(['project_id' => '..']), 'son « project_id » n\'est pas le nom d\'un projet'];
        yield 'Vertex, rangement en panne' => ['vertex', $partial([]), 'n\'a pas pu être lue (DomainException)', true];
    }

    public function testOnlyWhatSignsATokenIsReadInTheAccount(): void
    {
        $account = (array) json_decode(self::account('premier'), true);
        StoredKeys::hold([self::VERTEX => (string) json_encode($account + ['private_key_id' => 'k1', 'universe_domain' => ['x'], 'quota_project_id' => ['y']])]);
        $given = [];
        $platforms = new KeyedVertexPlatforms(new StoredKeys(), self::VERTEX, null, new MockHttpClient(), new MockClock(), credentials: static function (array $read) use (&$given): FetchAuthTokenInterface {
            $given = array_keys($read);

            return new ScriptedCredentials([]);
        });
        $platforms->in('eu');
        new KeyedVertexPlatforms(new StoredKeys(), self::VERTEX, null, new MockHttpClient(), new MockClock())->in('eu');

        self::assertEqualsCanonicalizing(['client_email', 'private_key', 'project_id', 'private_key_id'], $given);
    }

    public function testTheErrorOfAnAnonymousClassNeverShowsAPathOfTheServer(): void
    {
        $keys = new class implements ProviderKeys {
            public function key(string $platform): ?string
            {
                throw new class extends \DomainException {};
            }
        };

        try {
            new KeyedOvhPlatform($keys, self::OVH, new MockHttpClient())->checkKey();
            self::fail('La clé ne se lit pas.');
        } catch (MissingProviderKey $missing) {
            self::assertStringContainsString('(DomainException@anonymous)', $missing->getMessage());
            self::assertStringNotContainsString(__DIR__, $missing->getMessage());
        }
    }

    public function testThePlatformsSayWhatTheyServeWithoutAskingForTheKey(): void
    {
        StoredKeys::hold([]);
        $ovh = new KeyedOvhPlatform(new StoredKeys(), self::OVH, new MockHttpClient());
        $vertex = new KeyedVertexPlatforms(new StoredKeys(), self::VERTEX, null, new MockHttpClient(), new MockClock());

        self::assertSame(OvhPlatform::BATCH, $ovh->embeddingBatch('bge-m3'));
        self::assertSame(VertexEmbeddings::BATCH, $vertex->embeddingBatch('gemini-embedding-2'));
        self::assertSame('gpt-oss-120b', $ovh->getModelCatalog()->getModel('gpt-oss-120b')->getName());
        self::assertSame([], StoredKeys::$asked);
    }

    /** Les textes que la trace d'une erreur garde des appels du paquet. */
    private static function heldBy(\Throwable $failure): string
    {
        $held = '';

        foreach ($failure->getTrace() as $frame) {
            if (str_starts_with($frame['class'] ?? '', 'ArnaudMoncondhuy\\Synapse\\') && !str_starts_with($frame['class'], 'ArnaudMoncondhuy\\Synapse\\Tests\\')) {
                $held .= json_encode(array_filter($frame['args'] ?? [], static fn (mixed $given): bool => \is_scalar($given) || \is_array($given)), \JSON_PARTIAL_OUTPUT_ON_ERROR);
            }
        }

        return $held;
    }

    private function ask(Gateway $gateway): void
    {
        self::assertSame('ok', $gateway->ask(TestPurpose::Chat, new MessageBag(Message::ofUser('Bonjour')))->getContent());
    }

    private function failureOf(Gateway $gateway): ModelUnavailable
    {
        try {
            $gateway->ask(TestPurpose::Chat, new MessageBag(Message::ofUser('Bonjour')));
        } catch (ModelUnavailable $failure) {
            return $failure;
        }

        self::fail('Sans clé, aucun appel ne part.');
    }

    /**
     * @param non-empty-string $project
     */
    private static function account(string $project): string
    {
        self::$rsa ??= self::pem(2048);

        return (string) json_encode(['type' => 'service_account', 'client_email' => $project.'@atelier.test', 'private_key' => self::$rsa, 'project_id' => $project]);
    }

    private static function pem(int $bits): string
    {
        $key = openssl_pkey_new(['private_key_bits' => $bits, 'private_key_type' => \OPENSSL_KEYTYPE_RSA]);
        self::assertNotFalse($key);
        openssl_pkey_export($key, $pem);

        return (string) $pem;
    }

    /**
     * @param list<string>      $fallbacks
     * @param ?non-empty-string $project
     */
    private function gateway(string $model = 'ovh', array $fallbacks = [], ?string $project = null, ?InMemoryModelRests $rests = null): Gateway
    {
        $http = new MockHttpClient(function (string $method, string $url, array $request): JsonMockResponse {
            $bearer = preg_grep('/^Authorization: Bearer /', $request['headers']) ?: [''];
            $this->sent[] = ['url' => $url, 'bearer' => substr(array_values($bearer)[0], 22)];

            return new JsonMockResponse(str_contains($url, 'googleapis')
                ? ['candidates' => [['content' => ['parts' => [['text' => 'ok']]], 'finishReason' => 'STOP']]]
                : ['choices' => [['message' => ['role' => 'assistant', 'content' => 'ok'], 'finish_reason' => 'stop']]]);
        });
        $clock = new MockClock('2026-12-26 10:00:00');
        $credentials = function (array $account) use ($clock): FetchAuthTokenInterface {
            $this->accounts[] = $account['project_id'];

            return new ScriptedCredentials([['access_token' => 'jeton-de-'.$account['project_id'], 'expires_at' => $clock->now()->getTimestamp() + 3600]]);
        };
        $price = [['since' => '2026-01-01', 'currency' => 'USD', 'input' => 1.0, 'output' => 1.0]];
        $store = new InMemorySettingsStore();
        $store->add(new SettingsVersion('v1', $clock->now(), 'test', null, SettingsSchema::normalize([
            'currency' => 'USD',
            'zones' => ['default' => 'any'],
            'roles' => array_fill_keys(['light', 'standard', 'strong'], ['model' => $model, 'fallbacks' => $fallbacks]),
            'models' => [
                'ovh' => ['model' => 'gpt-oss-120b', 'platform' => self::OVH, 'family' => 'openai', 'region' => 'eu', 'prices' => $price],
                'vertex' => ['model' => 'gemini-3.5-flash', 'platform' => self::VERTEX, 'family' => 'gemini', 'region' => 'eu', 'prices' => $price],
            ],
        ])));

        $ovh = new KeyedOvhPlatform(new StoredKeys(), self::OVH, $http);
        $vertex = new KeyedVertexPlatforms(new StoredKeys(), self::VERTEX, $project, $http, $clock, credentials: $credentials);

        return new Gateway(
            $store,
            new ServiceLocator([
                self::OVH => static fn (): KeyedOvhPlatform => $ovh,
                self::VERTEX => static fn (): KeyedVertexPlatforms => $vertex,
            ]),
            new Ceilings($this->log, $clock),
            $this->log,
            $clock,
            $this->heard,
            rests: $rests,
        );
    }
}
