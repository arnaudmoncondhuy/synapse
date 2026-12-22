<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;

/**
 * Un SQLite qui range les valeurs nulles comme PostgreSQL : en tête d'un tri décroissant, en queue
 * d'un tri croissant.
 */
final class NullsAsPostgres implements Middleware
{
    public function wrap(Driver $driver): Driver
    {
        return new class($driver) extends AbstractDriverMiddleware {
            public function connect(array $params): Connection
            {
                return new class(parent::connect($params)) extends AbstractConnectionMiddleware {
                    public function prepare(string $sql): Statement
                    {
                        return parent::prepare(self::ordered($sql));
                    }

                    public function query(string $sql): Result
                    {
                        return parent::query(self::ordered($sql));
                    }

                    private static function ordered(string $sql): string
                    {
                        return (string) preg_replace(['/\bDESC\b/', '/\bASC\b/'], ['DESC NULLS FIRST', 'ASC NULLS LAST'], $sql);
                    }
                };
            }
        };
    }
}
