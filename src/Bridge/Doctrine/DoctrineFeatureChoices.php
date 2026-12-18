<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Doctrine;

use ArnaudMoncondhuy\Synapse\Feature;
use ArnaudMoncondhuy\Synapse\FeatureChoice;
use ArnaudMoncondhuy\Synapse\FeatureChoices;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;

/**
 * Les interrupteurs des personnes, en base, dans la table que décrit la correspondance Doctrine
 * du paquet : une ligne par personne et par fonction, la dernière qu'elle a choisie.
 */
final readonly class DoctrineFeatureChoices implements FeatureChoices
{
    public const string TABLE = 'synapse_feature_choice';

    public function __construct(
        private Connection $connection,
    ) {
    }

    public function choiceOf(string $account, Feature $feature): ?bool
    {
        $enabled = $this->connection->createQueryBuilder()
            ->select('enabled')
            ->from(self::TABLE)
            ->where('account = :account')
            ->andWhere('feature = :feature')
            ->setParameter('account', mb_substr($account, 0, 190))
            ->setParameter('feature', $feature->value)
            ->fetchOne();

        return false === $enabled ? null : (bool) $this->connection->convertToPHPValue($enabled, Types::BOOLEAN);
    }

    public function choose(FeatureChoice $choice): void
    {
        $key = ['account' => mb_substr($choice->account, 0, 190), 'feature' => $choice->feature->value];

        $this->connection->transactional(static function (Connection $connection) use ($key, $choice): void {
            $connection->delete(self::TABLE, $key);
            $connection->insert(self::TABLE, $key + ['enabled' => $choice->enabled, 'chosen_at' => $choice->chosenAt], [
                'enabled' => Types::BOOLEAN,
                'chosen_at' => Types::DATETIME_IMMUTABLE,
            ]);
        });
    }
}
