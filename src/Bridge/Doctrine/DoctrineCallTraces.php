<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Doctrine;

use ArnaudMoncondhuy\Synapse\CallTrace;
use ArnaudMoncondhuy\Synapse\CallTraces;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;

/**
 * Les traces en base, dans la table que décrit la correspondance Doctrine du paquet, écrites par
 * la connexion comme le journal.
 */
final readonly class DoctrineCallTraces implements CallTraces
{
    public const string TABLE = 'synapse_call_trace';

    public function __construct(
        private Connection $connection,
    ) {
    }

    public function record(CallTrace $trace): void
    {
        $this->connection->insert(self::TABLE, [
            'call_id' => $trace->callId,
            'recorded_at' => $trace->recordedAt,
            'system_prompt' => $trace->system,
            'messages' => $trace->messages,
            'tools' => $trace->tools,
            'answer' => $trace->answer,
            'tool_calls' => $trace->toolCalls,
            'finish' => $trace->finish,
            'request' => $trace->request,
            'response' => $trace->response,
        ], [
            'recorded_at' => Types::DATETIME_IMMUTABLE,
            'messages' => Types::JSON,
            'tools' => Types::JSON,
            'tool_calls' => Types::JSON,
        ]);
    }

    public function get(string $callId): ?CallTrace
    {
        $row = $this->connection->createQueryBuilder()
            ->select('*')
            ->from(self::TABLE)
            ->where('call_id = :id')
            ->setParameter('id', $callId)
            ->fetchAssociative();

        if (false === $row) {
            return null;
        }

        $text = static fn (string $column): ?string => null === $row[$column] ? null : (string) $row[$column];
        $list = static function (string $column) use ($row): array {
            $decoded = json_decode((string) $row[$column], true);

            return \is_array($decoded) ? array_values($decoded) : [];
        };

        /** @var list<array{role: string, text: string, files: int, tool: ?string}> $messages */
        $messages = $list('messages');
        /** @var list<array{name: string, description: string, parameters: ?string}> $tools */
        $tools = $list('tools');
        /** @var list<array{name: string, arguments: string}> $toolCalls */
        $toolCalls = $list('tool_calls');

        return new CallTrace(
            (string) $row['call_id'],
            new \DateTimeImmutable((string) $row['recorded_at']),
            $text('system_prompt'),
            $messages,
            $tools,
            $text('answer'),
            $toolCalls,
            $text('finish'),
            $text('request'),
            $text('response'),
        );
    }

    public function purge(\DateTimeImmutable $before): int
    {
        return (int) $this->connection->createQueryBuilder()
            ->delete(self::TABLE)
            ->where('recorded_at < :before')
            ->setParameter('before', $before, Types::DATETIME_IMMUTABLE)
            ->executeStatement();
    }
}
