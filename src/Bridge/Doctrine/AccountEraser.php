<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Doctrine;

use ArnaudMoncondhuy\Synapse\Bridge\Mcp\ServerConnections;
use ArnaudMoncondhuy\Synapse\Conversation\ConversationRemoved;
use ArnaudMoncondhuy\Synapse\ConversationQuery;
use ArnaudMoncondhuy\Synapse\Conversations;
use ArnaudMoncondhuy\Synapse\Evidence;
use ArnaudMoncondhuy\Synapse\EvidenceResolver;
use ArnaudMoncondhuy\Synapse\Fact;
use ArnaudMoncondhuy\Synapse\MemoryChunks;
use ArnaudMoncondhuy\Synapse\MemoryScope;
use ArnaudMoncondhuy\Synapse\ThreadState;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * Oublie un compte que l'application supprime, dans toutes les tables du paquet.
 *
 * Ce qui n'est qu'à lui s'efface : ses tâches programmées d'abord, pour qu'aucune ne passe plus, ses
 * fils avec leurs messages et leurs fichiers ({@see ConversationRemoved} part pour chacun), ses
 * serveurs ajoutés, sa mémoire, ses choix, ses traces. Ce qui sert à d'autres reste sans lui : les
 * relevés gardent leurs lignes et leurs coûts, un fait de sujet reste à ceux qui le lisent, sans
 * les mots qui le prouvaient.
 *
 * Recommencer ne change rien de plus, et finit un effacement interrompu. Une table absente est celle
 * d'une fonction dont l'application ne se sert pas.
 */
final readonly class AccountEraser
{
    /** Ce qui se lit à la place du compte, comme auteur d'une version des réglages ou d'une consigne. */
    public const string NOBODY = 'un compte effacé';

    /**
     * Ce qui s'efface ou perd le compte, dans l'ordre : les traces se retrouvent par le journal, qui
     * perd donc son compte après elles.
     */
    private const array STATEMENTS = [
        'DELETE FROM '.DoctrineInitiatives::TABLE.' WHERE account = :account',
        'DELETE FROM '.DoctrineKeptWords::TABLE.' WHERE account = :account',
        'DELETE FROM '.DoctrineQuestions::TABLE.' WHERE account = :account',
        'DELETE FROM '.DoctrineHeldAnswerStore::TABLE.' WHERE account = :account',
        'DELETE FROM '.DoctrineToolChoices::TABLE.' WHERE account = :account',
        'DELETE FROM '.DoctrineFeatureChoices::TABLE.' WHERE account = :account',
        'DELETE FROM '.DoctrineAddedServers::TABLE.' WHERE account = :account',
        // Sans compte, un geste compterait dans la limite de ce qui se fait au nom de personne.
        'DELETE FROM '.DoctrineGestures::TABLE.' WHERE account = :account',
        'DELETE FROM '.DoctrineFacts::TABLE.' WHERE account = :account',
        'UPDATE '.DoctrineFacts::TABLE.' SET author = NULL WHERE author = :account',
        'DELETE FROM synapse_memory WHERE account = :account',
        'UPDATE synapse_memory SET author = NULL WHERE author = :account',
        'DELETE FROM '.DoctrineCallTraces::TABLE.' WHERE call_id IN (SELECT id FROM '.DoctrineCallLog::TABLE.' WHERE account = :account)',
        'UPDATE '.DoctrineCallLog::TABLE.' SET account = NULL WHERE account = :account',
        'UPDATE '.DoctrineMcpCalls::TABLE.' SET account = NULL WHERE account = :account',
        'UPDATE '.DoctrineMissingReports::TABLE.' SET account = NULL WHERE account = :account',
        // Un agent sans client à lui porte le nom de la personne.
        'DELETE FROM '.DoctrineMcpAgents::TABLE.' WHERE agent = :account',
        'UPDATE '.DoctrineMcpAgents::TABLE.' SET account = NULL WHERE account = :account',
        'UPDATE '.DoctrineScheduledTasks::TABLE.' SET stopped_by = NULL WHERE stopped_by = :account',
        'UPDATE '.DoctrineSettingsStore::TABLE." SET author = '".self::NOBODY."' WHERE author = :account",
        'UPDATE '.DoctrinePromptStore::TABLE." SET author = '".self::NOBODY."' WHERE author = :account",
    ];

    /** L'erreur de PostgreSQL pour un texte qui n'a pas la forme de la colonne, un UUID par exemple. */
    private const string MISSHAPEN = '22P02';

    public function __construct(
        private Connection $connection,
        private Conversations $conversations,
        private MemoryChunks $chunks,
        private ?ServerConnections $servers = null,
        private ?EventDispatcherInterface $events = null,
        private ?DoctrineFacts $facts = null,
        private ?EvidenceResolver $resolver = null,
    ) {
    }

    /**
     * @param string $account le compte tel que l'application le donne au paquet
     */
    public function erase(string $account): void
    {
        $this->execute('DELETE FROM '.DoctrineScheduledTasks::TABLE.' WHERE account = :account', $account);
        $this->whenKept(fn () => $this->settleSharedFacts($account));
        $this->removeThreads($account);
        $this->whenKept(fn () => $this->servers?->removeAll($account));
        $this->whenKept(fn () => $this->chunks->forget($account, array_map(strval(...), array_keys($this->chunks->digests($account)))));

        foreach (self::STATEMENTS as $statement) {
            $this->execute($statement, $account);
        }
    }

    /**
     * Un fait de sujet que les autres comptes lisent leur reste, avec la seule sorte de ses preuves,
     * qui fait sa fiabilité : leur texte porte les mots du compte. Celui qu'ils ne lisent pas s'efface,
     * car sans son auteur rien ne dirait plus que sa source ne se confie pas.
     */
    private function settleSharedFacts(string $account): void
    {
        foreach ($this->facts?->ofAccount($account, true) ?? [] as $fact) {
            if (MemoryScope::Subject !== $fact->scope) {
                continue;
            }

            if (!$fact->isShown() || $this->withheld($account, $fact)) {
                $this->connection->delete(DoctrineFacts::TABLE, ['id' => $fact->id]);

                continue;
            }

            $kinds = [];

            foreach ($fact->shown() as $proof) {
                $kinds[$proof->kind] = ['kind' => $proof->kind, 'text' => ''];
            }

            $this->connection->update(DoctrineFacts::TABLE, ['reasoning' => '', 'evidence' => json_encode(array_values($kinds), \JSON_THROW_ON_ERROR), 'author' => null], ['id' => $fact->id]);
        }
    }

    private function withheld(string $account, Fact $fact): bool
    {
        return null !== $this->resolver && array_any($fact->evidence, fn (Evidence $proof): bool => $this->resolver->withholds($account, $proof));
    }

    private function removeThreads(string $account): void
    {
        $threads = $this->whenKept(fn (): array => $this->conversations->findConversations($account, new ConversationQuery(ThreadState::Any))) ?? [];

        foreach ($threads as $thread) {
            // Un écouteur qui échoue garde le fil : l'appel suivant l'efface et l'annonce.
            $this->connection->transactional(function () use ($thread): void {
                $messages = $this->conversations->messages($thread->id, 0, false);
                $this->conversations->remove($thread->id);
                $this->events?->dispatch(new ConversationRemoved($thread, $messages));
            });
        }
    }

    private function execute(string $statement, string $account): void
    {
        $this->whenKept(fn () => $this->connection->executeStatement($statement, ['account' => $account]));
    }

    /**
     * Fait ce travail, sauf quand sa table n'existe pas ou ne peut pas porter ce compte. Dans sa
     * propre transaction, un travail refusé n'arrête pas celle de l'application.
     *
     * @template T
     *
     * @param \Closure(): T $work
     *
     * @return T|null
     */
    private function whenKept(\Closure $work): mixed
    {
        try {
            return $this->connection->transactional($work);
        } catch (DriverException $refusal) {
            if ($refusal instanceof TableNotFoundException || self::MISSHAPEN === $refusal->getSQLState()) {
                return null;
            }

            throw $refusal;
        }
    }
}
