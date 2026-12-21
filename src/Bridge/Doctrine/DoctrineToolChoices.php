<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Doctrine;

use ArnaudMoncondhuy\Synapse\ToolChoice;
use ArnaudMoncondhuy\Synapse\ToolChoices;
use ArnaudMoncondhuy\Synapse\ToolConsent;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;

/**
 * Les choix des personnes pour les outils, en base, dans la table que décrit la correspondance
 * Doctrine du paquet : une ligne par personne et par outil, le dernier choix fait. Une valeur que
 * le paquet ne connaît pas se lit comme l'absence de choix.
 */
final readonly class DoctrineToolChoices implements ToolChoices
{
    public const string TABLE = 'synapse_tool_choice';

    public function __construct(
        private Connection $connection,
    ) {
    }

    public function of(string $account): array
    {
        $rows = $this->connection->createQueryBuilder()
            ->select('tool', 'consent')
            ->from(self::TABLE)
            ->where('account = :account')
            ->setParameter('account', mb_substr($account, 0, 190))
            ->fetchAllAssociative();

        $choices = [];

        foreach ($rows as $row) {
            $consent = ToolConsent::tryFrom((string) $row['consent']);

            if (null !== $consent) {
                $choices[(string) $row['tool']] = $consent;
            }
        }

        return $choices;
    }

    public function choose(ToolChoice $choice): void
    {
        $key = ['account' => mb_substr($choice->account, 0, 190), 'tool' => $choice->tool];

        $this->connection->transactional(static function (Connection $connection) use ($key, $choice): void {
            $connection->delete(self::TABLE, $key);
            $connection->insert(self::TABLE, $key + ['consent' => $choice->consent->value, 'chosen_at' => $choice->chosenAt], [
                'chosen_at' => Types::DATETIME_IMMUTABLE,
            ]);
        });
    }

    public function forget(string $account, string $tool): void
    {
        $this->connection->delete(self::TABLE, ['account' => mb_substr($account, 0, 190), 'tool' => $tool]);
    }
}
