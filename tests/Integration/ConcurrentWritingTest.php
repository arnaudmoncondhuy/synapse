<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Integration;

use ArnaudMoncondhuy\Synapse\Conversation\Chat;
use ArnaudMoncondhuy\Synapse\MessageRole;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryAnswerQueue;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\TestPurpose;
use ArnaudMoncondhuy\Synapse\Tests\Kernel\SynapseTestKernel;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;

/**
 * Plusieurs processus qui écrivent et répondent au même moment dans un même fil de la base : sur un
 * fichier SQLite, et sur PostgreSQL quand SYNAPSE_TEST_POSTGRES_URL nomme une base jetable.
 */
final class ConcurrentWritingTest extends TestCase
{
    private const int WRITERS = 4;

    private const int MESSAGES = 12;

    public function testMessagesWrittenAtTheSameTimeNeitherShareAPlaceNorEraseEachOtherInAFile(): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'synapse');

        try {
            $this->writeTogether('sqlite:///'.$file);
        } finally {
            unlink($file);
        }
    }

    public function testMessagesWrittenAtTheSameTimeNeitherShareAPlaceNorEraseEachOtherInPostgres(): void
    {
        $url = getenv('SYNAPSE_TEST_POSTGRES_URL');

        if (!\is_string($url) || '' === $url) {
            self::markTestSkipped('SYNAPSE_TEST_POSTGRES_URL ne nomme aucune base PostgreSQL.');
        }

        $this->writeTogether($url.(str_contains($url, 'serverVersion=') ? '' : (str_contains($url, '?') ? '&' : '?').'serverVersion=16.0'));
    }

    private function writeTogether(string $database): void
    {
        $kernel = new SynapseTestKernel(['answer_queue' => InMemoryAnswerQueue::class, 'chat' => ['while_answering' => true]], services: [InMemoryAnswerQueue::class => InMemoryAnswerQueue::class], database: $database);
        $kernel->boot();
        $manager = $kernel->getContainer()->get('doctrine.orm.entity_manager');
        \assert($manager instanceof EntityManagerInterface);
        $schema = new SchemaTool($manager);

        // La base de PostgreSQL est jetable, et peut garder les tables du passage d'avant.
        foreach ($schema->getCreateSchemaSql($manager->getMetadataFactory()->getAllMetadata()) as $sql) {
            if (1 === preg_match('/^CREATE TABLE (\S+)/', $sql, $table)) {
                $manager->getConnection()->executeStatement('DROP TABLE IF EXISTS '.$table[1]);
            }
        }

        $schema->createSchema($manager->getMetadataFactory()->getAllMetadata());
        $chat = $kernel->getContainer()->get('test.chat');
        \assert($chat instanceof Chat);
        $thread = $chat->open(TestPurpose::Chat, 'compte-1');
        $writers = [];

        for ($i = 0; $i < self::WRITERS; ++$i) {
            $errors = tmpfile();
            \assert(false !== $errors);
            $writer = proc_open([\PHP_BINARY, \dirname(__DIR__).'/Fixture/write-in-thread.php', $database, $thread->id, 'n'.$i, (string) self::MESSAGES], [1 => $errors, 2 => $errors], $pipes);
            \assert(false !== $writer);
            $writers[] = [$writer, $errors];
        }

        foreach ($writers as [$writer, $errors]) {
            $code = proc_close($writer);
            rewind($errors);
            self::assertSame(0, $code, (string) stream_get_contents($errors));
        }

        $messages = $chat->messages($thread);
        self::assertCount(2 * self::WRITERS * self::MESSAGES, $messages);
        self::assertSame(array_keys($messages), array_column($messages, 'position'), 'chacun sa place, sans trou');
        $said = [];

        foreach (array_chunk($messages, 2) as [$asked, $answer]) {
            self::assertSame([MessageRole::User, MessageRole::Assistant], [$asked->role, $answer->role]);
            self::assertSame('Réponse à '.$asked->text, $answer->text, 'chaque réponse sous son message');
            $said[] = $asked->text;
        }

        self::assertCount(self::WRITERS * self::MESSAGES, array_unique($said));
        self::assertNull($chat->find($thread->id, 'compte-1')?->doing, 'plus aucune réponse n\'est attendue');
        $kernel->shutdown();
    }
}
