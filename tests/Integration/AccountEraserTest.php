<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Integration;

use ArnaudMoncondhuy\Synapse\Bridge\Doctrine\AccountEraser;
use ArnaudMoncondhuy\Synapse\Bridge\Doctrine\DoctrineFacts;
use ArnaudMoncondhuy\Synapse\Bridge\Doctrine\DoctrinePromptStore;
use ArnaudMoncondhuy\Synapse\Bridge\Doctrine\DoctrineSettingsStore;
use ArnaudMoncondhuy\Synapse\Bridge\Doctrine\PostgresMemoryChunks;
use ArnaudMoncondhuy\Synapse\Conversation\Chat;
use ArnaudMoncondhuy\Synapse\Conversation\ConversationRemoved;
use ArnaudMoncondhuy\Synapse\ConversationMessage;
use ArnaudMoncondhuy\Synapse\Conversations;
use ArnaudMoncondhuy\Synapse\Evidence;
use ArnaudMoncondhuy\Synapse\EvidenceKinds;
use ArnaudMoncondhuy\Synapse\EvidenceReference;
use ArnaudMoncondhuy\Synapse\EvidenceResolver;
use ArnaudMoncondhuy\Synapse\Fact;
use ArnaudMoncondhuy\Synapse\FactCertainty;
use ArnaudMoncondhuy\Synapse\FactMemories;
use ArnaudMoncondhuy\Synapse\FactOrigin;
use ArnaudMoncondhuy\Synapse\Memory;
use ArnaudMoncondhuy\Synapse\MemoryChunk;
use ArnaudMoncondhuy\Synapse\MemoryChunks;
use ArnaudMoncondhuy\Synapse\MemoryOrigin;
use ArnaudMoncondhuy\Synapse\MemoryScope;
use ArnaudMoncondhuy\Synapse\MessageRole;
use ArnaudMoncondhuy\Synapse\Reliability;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryMemoryChunks;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\HeardEvents;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\TestPurpose;
use ArnaudMoncondhuy\Synapse\Tests\Kernel\SynapseTestKernel;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Uid\Uuid;

/**
 * Ce que devient, dans chaque table du paquet, un compte que l'application supprime ; sur SQLite, et
 * sur PostgreSQL quand SYNAPSE_TEST_POSTGRES_URL nomme une base jetable.
 */
final class AccountEraserTest extends TestCase
{
    /** La ligne s'en va avec le compte. */
    private const string GONE = 'gone';

    /** La ligne reste, sans le compte. */
    private const string KEPT = 'kept';

    /**
     * Toutes les tables du paquet, avec leurs colonnes qui peuvent porter un compte. Une table neuve
     * s'ajoute ici et, si elle porte un compte, dans {@see AccountEraser}.
     */
    private const array TABLES = [
        'synapse_added_server' => ['account'],
        'synapse_burst' => [],
        'synapse_call_trace' => [],
        'synapse_conversation' => ['account'],
        'synapse_conversation_attachment' => [],
        'synapse_conversation_message' => [],
        'synapse_fact' => ['account', 'author'],
        'synapse_feature_choice' => ['account'],
        'synapse_gesture' => ['account'],
        'synapse_held_answer' => ['account'],
        'synapse_initiative' => ['account'],
        'synapse_kept_word' => ['account'],
        'synapse_mcp_agent_address' => ['account', 'agent'],
        'synapse_mcp_call' => ['account'],
        'synapse_memory' => ['account', 'author'],
        'synapse_memory_chunk' => ['account_id'],
        'synapse_missing_report' => ['account'],
        'synapse_model_call' => ['account'],
        'synapse_model_rest' => [],
        'synapse_question' => ['account'],
        'synapse_scheduled_task' => ['account', 'stopped_by'],
        'synapse_prompt_version' => ['author'],
        'synapse_settings_version' => ['author'],
        'synapse_task_pass' => [],
        'synapse_tool_choice' => ['account'],
    ];

    /** Les colonnes dont le nom fait penser à un compte, et qui n'en portent jamais. */
    private const array NOT_ACCOUNTS = ['synapse_fact.replaced_by', 'synapse_fact.held_by'];

    private ?SynapseTestKernel $kernel = null;

    private int $made = 0;

    protected function tearDown(): void
    {
        $this->kernel?->shutdown();
        new Filesystem()->remove(SynapseTestKernel::folder());
    }

    public function testEveryTableOfThePackageSaysWhichOfItsColumnsHoldAnAccount(): void
    {
        $manager = $this->boot();
        $tables = [];

        foreach ($manager->getMetadataFactory()->getAllMetadata() as $entity) {
            $tables[] = $entity->getTableName();

            foreach ($entity->getColumnNames() as $column) {
                if (1 === preg_match('/(account|author|agent|owner|person|user|_by)/', $column) && !\in_array($entity->getTableName().'.'.$column, self::NOT_ACCOUNTS, true)) {
                    self::assertContains($column, self::TABLES[$entity->getTableName()] ?? [], \sprintf('Dire ici, et dans AccountEraser, ce que devient %s.%s quand un compte disparaît.', $entity->getTableName(), $column));
                }
            }
        }

        foreach (glob(\dirname(__DIR__, 2).'/src/Bridge/Doctrine/*.php') ?: [] as $file) {
            preg_match_all("/const string \\w+ = '(synapse_\\w+)'/", (string) file_get_contents($file), $named);
            $tables = [...$tables, ...$named[1]];
        }

        foreach (array_unique($tables) as $table) {
            self::assertArrayHasKey($table, self::TABLES, \sprintf('Dire ici, et dans AccountEraser, ce que devient un compte dans la table %s.', $table));
        }
    }

    #[TestWith([true])]
    #[TestWith([false], 'les serveurs ajoutés éteints depuis')]
    public function testAnErasedAccountIsLeftInNoTableAndNothingOfAnotherOneIsTouched(bool $servers): void
    {
        $this->eraseFromEveryTable($this->boot(new SynapseTestKernel(['added_servers' => ['enabled' => $servers, 'permission' => 'anyone'], 'memory' => ['chunks' => InMemoryMemoryChunks::class]], services: [InMemoryMemoryChunks::class => InMemoryMemoryChunks::class])));
    }

    public function testAnErasedAccountIsLeftInNoTableOfPostgres(): void
    {
        $manager = $this->bootPostgres(['added_servers' => ['enabled' => true, 'permission' => 'anyone']]);

        foreach (PostgresMemoryChunks::schema() as $sql) {
            $manager->getConnection()->executeStatement($sql);
        }

        $this->eraseFromEveryTable($manager);
        self::assertSame(['paul'], $manager->getConnection()->fetchFirstColumn('SELECT DISTINCT account_id FROM synapse_memory_chunk'));
    }

    public function testEachThreadOfAnErasedAccountLeavesWithItsMessagesItsFilesAndItsEvent(): void
    {
        $manager = $this->boot();
        $chat = $this->service('test.chat', Chat::class);
        $threads = $this->service('test.conversations', Conversations::class);
        $kept = $chat->open(TestPurpose::Chat, 'anne');
        $trashed = $chat->trash($chat->open(TestPurpose::Chat, 'anne', 'projet:1'));
        $other = $chat->open(TestPurpose::Chat, 'paul', 'projet:1');

        foreach ([$kept, $trashed, $other] as $thread) {
            $threads->replaceFrom($thread->id, 0, [new ConversationMessage(Uuid::v7()->toRfc4122(), $thread->id, 0, MessageRole::User, ['text' => 'Bonjour'], new \DateTimeImmutable())]);
        }

        $heard = $this->service('test.heard_events', HeardEvents::class);
        $before = \count($heard->events());

        $this->eraser()->erase('anne');

        $removed = [];

        foreach (\array_slice($heard->events(), $before) as $event) {
            self::assertInstanceOf(ConversationRemoved::class, $event);
            $removed[$event->conversation->id] = \count($event->messages);
        }

        self::assertEqualsCanonicalizing([$kept->id => 1, $trashed->id => 1], $removed, 'ceux de la corbeille aussi');
        self::assertEqualsCanonicalizing([$kept->id, $trashed->id], array_keys($removed));
        self::assertSame([$other->id], $manager->getConnection()->fetchFirstColumn('SELECT conversation FROM synapse_conversation_message'));

        $this->eraser()->erase('anne');
        self::assertCount($before + 2, $heard->events(), 'recommencer n\'annonce rien de plus');
    }

    public function testANoteSharedBySubjectStaysForTheOthersWithoutTheErasedAccountUnlessItWasForgotten(): void
    {
        $manager = $this->boot();
        $notes = $this->service('test.fact_memories', FactMemories::class);
        $note = static fn (string $text, ?string $subject): Memory => new Memory(Uuid::v7()->toRfc4122(), null === $subject ? MemoryScope::Person : MemoryScope::Subject, null === $subject ? 'anne' : null, $subject, $text, MemoryOrigin::Typed, 'anne', new \DateTimeImmutable());
        $forgotten = $note('Le portail reste ouvert.', 'atelier:1');

        foreach ([$note('Prend son café sans sucre.', null), $note('Le code du compresseur est au mur.', 'atelier:1'), $forgotten] as $one) {
            $notes->add($one);
        }

        self::assertTrue($notes->forget($forgotten->id, 'anne'));

        $this->eraser()->erase('anne');

        self::assertSame(['Le code du compresseur est au mur.'], $manager->getConnection()->fetchFirstColumn('SELECT statement FROM synapse_fact'));
        $shared = $notes->recall('paul', 'atelier:1');
        self::assertSame(['Le code du compresseur est au mur.'], array_map(static fn (Memory $memory): string => $memory->text, $shared));
        self::assertNull($shared[0]->author);
        self::assertSame([FactCertainty::Sure, Reliability::Person], [$shared[0]->certainty, $shared[0]->reliability], 'aussi fiable qu\'avant');
        self::assertSame([['', '[{"kind":"said","text":""}]']], $manager->getConnection()->fetchAllNumeric('SELECT reasoning, evidence FROM synapse_fact'), 'sans les mots du compte');
    }

    public function testASharedFactTheOthersCouldNotReadLeavesWithTheErasedAccount(): void
    {
        $manager = $this->boot();
        $facts = new DoctrineFacts($manager->getConnection(), EvidenceKinds::declared(['note' => ['rank' => 'life', 'source' => true]]));
        $resolver = new class implements EvidenceResolver {
            public function resolve(string $account, EvidenceReference $reference): ?Evidence
            {
                return null;
            }

            public function withholds(string $account, Evidence $proof): bool
            {
                return 'anne' === $account && 'note-secrete' === $proof->source;
            }
        };
        $retain = static function (string $statement, ?string $source, FactCertainty $certainty) use ($facts): void {
            $facts->save(Fact::retained(Uuid::v7()->toRfc4122(), MemoryScope::Subject, null, 'atelier:1', 'anne', $statement, 'Déduit.', $certainty, [new Evidence('note', 'Mot pour mot.', $source, Reliability::Life)], FactOrigin::Assistant, new \DateTimeImmutable()));
        };
        $retain('Le compresseur fuit.', 'note-ouverte', FactCertainty::Probable);
        $retain('Le code est sous le tapis.', 'note-secrete', FactCertainty::Probable);
        $retain('Le portail serait à changer.', 'note-ouverte', FactCertainty::Hypothesis);
        $read = static fn (): array => array_map(static fn (Memory $memory): string => $memory->text, new FactMemories($facts, $resolver)->recall('paul', 'atelier:1'));
        self::assertSame(['Le compresseur fuit.'], $read());

        new AccountEraser($manager->getConnection(), $this->service('test.conversations', Conversations::class), new InMemoryMemoryChunks(), facts: $facts, resolver: $resolver)->erase('anne');

        self::assertSame(['Le compresseur fuit.'], $read());
        self::assertSame(['Le compresseur fuit.'], $manager->getConnection()->fetchFirstColumn('SELECT statement FROM synapse_fact'));
    }

    public function testAThreadWhoseListenerFailedIsKeptAndAnnouncedByTheNextCall(): void
    {
        $manager = $this->boot();
        $thread = $this->service('test.chat', Chat::class)->open(TestPurpose::Chat, 'anne');
        $listener = new class implements EventDispatcherInterface {
            /** @var list<string> */
            public array $told = [];

            public bool $fails = true;

            public function dispatch(object $event): object
            {
                if ($this->fails) {
                    throw new \RuntimeException('Le disque ne répond pas.');
                }

                if ($event instanceof ConversationRemoved) {
                    $this->told[] = $event->conversation->id;
                }

                return $event;
            }
        };
        $eraser = new AccountEraser($manager->getConnection(), $this->service('test.conversations', Conversations::class), new InMemoryMemoryChunks(), events: $listener);

        try {
            $eraser->erase('anne');
            self::fail('L\'erreur de l\'écouteur remonte.');
        } catch (\RuntimeException $failure) {
            self::assertSame('Le disque ne répond pas.', $failure->getMessage());
        }

        self::assertSame([$thread->id], $manager->getConnection()->fetchFirstColumn('SELECT id FROM synapse_conversation'));
        $listener->fails = false;
        $eraser->erase('anne');
        self::assertSame([$thread->id], $listener->told);
        self::assertSame([], $manager->getConnection()->fetchFirstColumn('SELECT id FROM synapse_conversation'));
    }

    public function testATableThatIsAbsentStopsNothingAndStartingAgainChangesNothingMore(): void
    {
        $manager = $this->boot();
        $this->eraseWithoutMostTables($manager);
    }

    public function testATableThatIsAbsentDoesNotBreakTheTransactionOfTheApplicationInPostgres(): void
    {
        $manager = $this->bootPostgres(['memory' => ['table' => 'app_memory_chunk']]);

        foreach (PostgresMemoryChunks::schema('app_memory_chunk', accountType: 'UUID') as $sql) {
            $manager->getConnection()->executeStatement($sql);
        }

        $this->eraseWithoutMostTables($manager);
    }

    private function eraseWithoutMostTables(EntityManagerInterface $manager): void
    {
        $connection = $manager->getConnection();
        [$call] = $this->insert($manager, 'synapse_model_call', ['account' => 'anne', 'cost_micros' => 1200]);

        foreach ($manager->getMetadataFactory()->getAllMetadata() as $entity) {
            if ('synapse_model_call' !== $entity->getTableName()) {
                $connection->executeStatement('DROP TABLE '.$entity->getTableName());
            }
        }

        foreach ([1, 2] as $ignored) {
            $connection->transactional(fn () => $this->eraser()->erase('anne'));
            self::assertSame([['id' => $call['id'], 'account' => null, 'cost_micros' => 1200]], $connection->fetchAllAssociative('SELECT id, account, cost_micros FROM synapse_model_call'));
        }
    }

    private function eraseFromEveryTable(EntityManagerInterface $manager): void
    {
        $connection = $manager->getConnection();
        $chunks = $this->service('test.memory_chunks', MemoryChunks::class);
        /** @var list<array{string, array<string, mixed>, array<string, mixed>, string}> $expected la table, la clé, la ligne et ce qu'elle devient */
        $expected = [];
        $add = function (string $fate, string $table, array $values) use ($manager, &$expected): array {
            [$key, $row] = $this->insert($manager, $table, $values);
            $expected[] = [$table, $key, $row, $fate];

            return $row;
        };

        foreach (['anne' => [self::GONE, self::KEPT], 'paul' => ['same', 'same']] as $account => [$gone, $kept]) {
            foreach (['synapse_added_server', 'synapse_feature_choice', 'synapse_gesture', 'synapse_held_answer', 'synapse_initiative', 'synapse_kept_word', 'synapse_question', 'synapse_scheduled_task', 'synapse_tool_choice'] as $table) {
                $add($gone, $table, ['account' => $account]);
            }

            foreach (['synapse_mcp_call', 'synapse_mcp_agent_address', 'synapse_missing_report'] as $table) {
                $add($kept, $table, ['account' => $account]);
            }

            $thread = $add($gone, 'synapse_conversation', ['account' => $account]);
            $message = $add($gone, 'synapse_conversation_message', ['conversation' => $thread['id']]);
            $add($gone, 'synapse_conversation_attachment', ['conversation' => $thread['id'], 'message' => $message['id']]);
            $add($gone, 'synapse_call_trace', ['call_id' => $add($kept, 'synapse_model_call', ['account' => $account])['id']]);
            $add($gone, 'synapse_mcp_agent_address', ['agent' => $account]);
            $add($kept, 'synapse_scheduled_task', ['account' => 'zoe', 'stopped_by' => $account]);
            $add($kept, 'synapse_settings_version', ['author' => $account]);
            $add($kept, 'synapse_prompt_version', ['author' => $account]);

            foreach (['synapse_fact', 'synapse_memory'] as $table) {
                $add($gone, $table, ['scope' => 'person', 'account' => $account, 'author' => $account]);
                $add($kept, $table, ['scope' => 'subject', 'subject' => 'atelier:1', 'author' => $account, ...('synapse_fact' === $table ? ['certainty' => 'sure', 'origin' => 'human', 'status' => 'active'] : [])]);
            }

            $add($kept, 'synapse_fact', ['scope' => 'person', 'account' => 'zoe', 'author' => $account]);
            $add($gone, 'synapse_fact', ['scope' => 'subject', 'subject' => 'atelier:1', 'author' => $account, 'closed_at' => new \DateTimeImmutable('2026-12-01')]);
            $add($gone, 'synapse_fact', ['scope' => 'subject', 'subject' => 'atelier:1', 'author' => $account, 'certainty' => 'sure', 'origin' => 'human', 'status' => 'rejected']);
            $chunks->keep($account, new MemoryChunk('note', 'n-1', 0, new \DateTimeImmutable('2026-12-01'), 'Une note', 'Vidange jeudi.'));
            $chunks->keep($account, new MemoryChunk('note', 'n-1', 1, new \DateTimeImmutable('2026-12-01'), 'Une note', 'Pneus vendredi.'));
        }

        foreach (['synapse_burst', 'synapse_model_rest', 'synapse_task_pass', 'synapse_gesture'] as $table) {
            $add('same', $table, []);
        }

        self::assertEqualsCanonicalizing(array_keys(self::TABLES), array_values(array_unique([...array_column($expected, 0), PostgresMemoryChunks::TABLE])), 'chaque table du paquet est essayée');

        $this->eraser()->erase('anne');

        foreach ($expected as [$table, $key, $row, $fate]) {
            $where = implode(' AND ', array_map(static fn (string $column): string => $column.' = :'.$column, array_keys($key)));
            $found = $connection->fetchAssociative(\sprintf('SELECT * FROM %s WHERE %s', $table, $where), $key);

            if (self::GONE === $fate) {
                self::assertFalse($found, \sprintf('%s : une ligne du compte effacé reste.', $table));

                continue;
            }

            if (self::KEPT === $fate) {
                $row = array_map(static fn (mixed $value): mixed => 'anne' === $value ? (\in_array($table, [DoctrineSettingsStore::TABLE, DoctrinePromptStore::TABLE], true) ? AccountEraser::NOBODY : null) : $value, $row);

                if ('synapse_fact' === $table && 'subject' === $row['scope']) {
                    $row['reasoning'] = '';
                }
            }

            self::assertIsArray($found, \sprintf('%s : une ligne à garder est partie.', $table));
            self::assertEquals($row, self::readable($found), $table);
        }

        foreach ($manager->getMetadataFactory()->getAllMetadata() as $entity) {
            foreach ($connection->fetchAllAssociative('SELECT * FROM '.$entity->getTableName()) as $row) {
                self::assertNotContains('anne', self::readable($row), $entity->getTableName());
            }
        }

        self::assertSame([], $chunks->digests('anne'));
        self::assertCount(2, $chunks->digests('paul'));
    }

    /**
     * Écrit une ligne dans une table du paquet, chaque colonne remplie selon son type.
     *
     * @param array<string, mixed> $values
     *
     * @return array{array<string, mixed>, array<string, mixed>} la clé de la ligne, puis la ligne telle que la base la rend
     */
    private function insert(EntityManagerInterface $manager, string $table, array $values): array
    {
        $entity = array_find($manager->getMetadataFactory()->getAllMetadata(), static fn (ClassMetadata $one): bool => $table === $one->getTableName());
        self::assertNotNull($entity, $table);
        $types = [];

        foreach ($entity->fieldMappings as $field) {
            $types[$field->columnName] = $field->type;
            /** @var class-string<\BackedEnum>|null $enum */
            $enum = $field->enumType;
            $values[$field->columnName] ??= match (true) {
                true === $field->nullable => null,
                null !== $enum => $enum::cases()[0]->value,
                default => match ($field->type) {
                    Types::GUID => Uuid::v7()->toRfc4122(),
                    Types::DATETIME_IMMUTABLE => new \DateTimeImmutable('2026-12-01 09:00:00'),
                    Types::JSON => [],
                    Types::INTEGER, Types::BIGINT => ++$this->made,
                    Types::BOOLEAN => true,
                    default => 'x'.++$this->made,
                },
            };
        }

        $connection = $manager->getConnection();
        $connection->insert($table, $values, $types);
        $key = array_intersect_key($values, array_flip($entity->getIdentifierColumnNames()));
        $row = $connection->fetchAssociative(\sprintf('SELECT * FROM %s WHERE %s', $table, implode(' AND ', array_map(static fn (string $column): string => $column.' = :'.$column, array_keys($key)))), $key);
        self::assertIsArray($row);

        return [$key, self::readable($row)];
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed> la même ligne, ses fichiers lus
     */
    private static function readable(array $row): array
    {
        return array_map(static fn (mixed $value): mixed => \is_resource($value) ? stream_get_contents($value) : $value, $row);
    }

    private function eraser(): AccountEraser
    {
        return $this->service(AccountEraser::class, AccountEraser::class);
    }

    private function boot(SynapseTestKernel $kernel = new SynapseTestKernel()): EntityManagerInterface
    {
        $this->kernel = $kernel;
        $kernel->boot();
        $manager = $this->service('doctrine.orm.entity_manager', EntityManagerInterface::class);
        new SchemaTool($manager)->createSchema($manager->getMetadataFactory()->getAllMetadata());

        return $manager;
    }

    /**
     * La base de PostgreSQL est jetable, et peut garder les tables du passage d'avant.
     *
     * @param array<string, mixed> $synapse
     */
    private function bootPostgres(array $synapse): EntityManagerInterface
    {
        $url = getenv('SYNAPSE_TEST_POSTGRES_URL');

        if (!\is_string($url) || '' === $url) {
            self::markTestSkipped('SYNAPSE_TEST_POSTGRES_URL ne nomme aucune base PostgreSQL.');
        }

        $this->kernel = new SynapseTestKernel($synapse, database: $url.(str_contains($url, 'serverVersion=') ? '' : (str_contains($url, '?') ? '&' : '?').'serverVersion=16.0'));
        $this->kernel->boot();
        $connection = $this->service('doctrine.dbal.default_connection', Connection::class);

        foreach ([...array_keys(self::TABLES), 'app_memory_chunk'] as $table) {
            $connection->executeStatement('DROP TABLE IF EXISTS '.$table);
        }

        $manager = $this->service('doctrine.orm.entity_manager', EntityManagerInterface::class);
        new SchemaTool($manager)->createSchema($manager->getMetadataFactory()->getAllMetadata());

        return $manager;
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function service(string $id, string $class): object
    {
        $service = $this->kernel?->getContainer()->get($id);
        self::assertInstanceOf($class, $service);

        return $service;
    }
}
