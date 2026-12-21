<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Doctrine;

use ArnaudMoncondhuy\Synapse\ChunkQuery;
use ArnaudMoncondhuy\Synapse\MemoryChunk;
use ArnaudMoncondhuy\Synapse\MemoryChunks;
use ArnaudMoncondhuy\Synapse\MemoryHit;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Symfony\Component\Uid\Uuid;

/**
 * Les morceaux de la mémoire dans PostgreSQL : une recherche plein texte dans la langue que la
 * configuration de recherche dit (`text_search` : « french », « simple », ou celle de l'application,
 * sans accents par exemple), et une recherche par le sens sur des empreintes rangées en `halfvec`
 * (l'extension pgvector, 0.7 au moins). Doctrine ne connaît ni l'une ni l'autre : la table n'est pas
 * décrite à Doctrine, l'application la crée par une migration ({@see schema()}) et l'écarte de la
 * comparaison des schémas (`doctrine.dbal.schema_filter`).
 *
 * Une application qui a déjà sa table de morceaux la garde, empreintes comprises, pourvu qu'elle ait
 * ces colonnes : `id`, `account_id`, `source`, `source_id`, `part`, `happened_at`, `title`, `text`,
 * `digest`, `by_sense`, `words` (le vecteur plein texte, titre en poids A), `embedding`, `model`,
 * `kept_at`, et l'unicité sur `account_id, source, source_id, part`.
 */
final readonly class PostgresMemoryChunks implements MemoryChunks
{
    public const string TABLE = 'synapse_memory_chunk';

    /**
     * @param string $table      la table des morceaux
     * @param string $textSearch la configuration de recherche plein texte de PostgreSQL, celle qui a rempli `words`
     */
    public function __construct(
        private Connection $connection,
        private string $table = self::TABLE,
        private string $textSearch = 'simple',
    ) {
        self::checkName($table);
        self::checkName($textSearch);
    }

    /**
     * Ce qu'une migration écrit pour créer la table : l'extension pgvector, la table, ses index.
     *
     * @param string $accountType le type des comptes et des identifiants de sources : VARCHAR(190), ou UUID quand ce sont des UUID
     *
     * @return list<string>
     */
    public static function schema(string $table = self::TABLE, string $textSearch = 'simple', int $dimensions = 3072, string $accountType = 'VARCHAR(190)'): array
    {
        self::checkName($table);
        self::checkName($textSearch);

        if ($dimensions < 16 || $dimensions > 16000) {
            throw new \InvalidArgumentException('Une empreinte de halfvec compte de 16 à 16 000 nombres.');
        }

        if (!\in_array(strtoupper($accountType), ['VARCHAR(190)', 'UUID', 'TEXT'], true)) {
            throw new \InvalidArgumentException('Les comptes se rangent en VARCHAR(190), UUID ou TEXT.');
        }

        return [
            'CREATE EXTENSION IF NOT EXISTS vector',
            \sprintf(<<<'SQL'
                CREATE TABLE %1$s (
                    id UUID NOT NULL,
                    account_id %4$s NOT NULL,
                    source VARCHAR(16) NOT NULL,
                    source_id %4$s NOT NULL,
                    part SMALLINT NOT NULL,
                    happened_at TIMESTAMP(0) WITH TIME ZONE NOT NULL,
                    title VARCHAR(300) NOT NULL,
                    text TEXT NOT NULL,
                    digest CHAR(32) NOT NULL,
                    by_sense BOOLEAN NOT NULL,
                    words TSVECTOR GENERATED ALWAYS AS (setweight(to_tsvector('%2$s'::regconfig, title), 'A') || to_tsvector('%2$s'::regconfig, text)) STORED,
                    embedding HALFVEC(%3$d) DEFAULT NULL,
                    model VARCHAR(64) DEFAULT NULL,
                    kept_at TIMESTAMP(0) WITH TIME ZONE NOT NULL,
                    PRIMARY KEY (id)
                )
                SQL, $table, $textSearch, $dimensions, strtoupper($accountType)),
            \sprintf('CREATE UNIQUE INDEX %1$s_thing ON %1$s (account_id, source, source_id, part)', $table),
            \sprintf('CREATE INDEX %1$s_words ON %1$s USING GIN (words)', $table),
            \sprintf('CREATE INDEX %1$s_when ON %1$s (account_id, happened_at)', $table),
        ];
    }

    /**
     * Ce qu'une migration écrit pour une configuration de recherche qui lit une langue sans tenir
     * compte des accents : « échéance » se retrouve en tapant « echeance ».
     *
     * @param string $language la configuration de PostgreSQL qu'elle copie : « french », « english »…
     *
     * @return list<string>
     */
    public static function unaccented(string $name, string $language = 'french'): array
    {
        self::checkName($name);
        self::checkName($language);

        return [
            'CREATE EXTENSION IF NOT EXISTS unaccent',
            \sprintf("DO $$ BEGIN IF NOT EXISTS (SELECT 1 FROM pg_ts_config WHERE cfgname = '%1\$s') THEN CREATE TEXT SEARCH CONFIGURATION %1\$s (COPY = %2\$s); ALTER TEXT SEARCH CONFIGURATION %1\$s ALTER MAPPING FOR hword, hword_part, word WITH unaccent, %2\$s_stem; END IF; END $$", $name, $language),
        ];
    }

    public function digests(string $account): array
    {
        $kept = [];

        foreach ($this->connection->fetchAllAssociative(\sprintf('SELECT source, source_id, part, digest FROM %s WHERE account_id = :account', $this->table), ['account' => $account]) as $row) {
            $kept[$row['source'].'|'.$row['source_id'].'|'.$row['part']] = trim((string) $row['digest']);
        }

        return $kept;
    }

    public function keep(string $account, MemoryChunk $chunk): void
    {
        $this->connection->executeStatement(\sprintf(<<<'SQL'
            INSERT INTO %s (id, account_id, source, source_id, part, happened_at, title, text, digest, by_sense, embedding, model, kept_at)
            VALUES (:id, :account, :source, :source_id, :part, :at, :title, :text, :digest, :by_sense, NULL, NULL, now())
            ON CONFLICT (account_id, source, source_id, part) DO UPDATE SET happened_at = EXCLUDED.happened_at, title = EXCLUDED.title,
                text = EXCLUDED.text, digest = EXCLUDED.digest, by_sense = EXCLUDED.by_sense, embedding = NULL, model = NULL, kept_at = now()
            SQL, $this->table), [
            'id' => Uuid::v7()->toRfc4122(),
            'account' => $account,
            'source' => $chunk->source,
            'source_id' => $chunk->sourceId,
            'part' => $chunk->part,
            'at' => $chunk->at->format(\DATE_ATOM),
            'title' => mb_substr($chunk->title, 0, MemoryChunk::MAX_TITLE),
            'text' => $chunk->text,
            'digest' => $chunk->digest(),
            'by_sense' => $chunk->bySense,
        ], ['part' => Types::INTEGER, 'by_sense' => Types::BOOLEAN]);
    }

    public function forget(string $account, array $keys): int
    {
        $gone = 0;

        foreach ($keys as $key) {
            [$source, $sourceId, $part] = explode('|', $key, 3) + ['', '', '0'];
            $gone += (int) $this->connection->executeStatement(
                \sprintf('DELETE FROM %s WHERE account_id = :account AND source = :source AND source_id = :source_id AND part = :part', $this->table),
                ['account' => $account, 'source' => $source, 'source_id' => $sourceId, 'part' => (int) $part],
                ['part' => Types::INTEGER],
            );
        }

        return $gone;
    }

    public function awaitingSense(string $account, int $limit): array
    {
        $rows = [];

        foreach ($this->connection->fetchAllAssociative(\sprintf('SELECT id, title, text FROM %s WHERE account_id = :account AND by_sense AND embedding IS NULL ORDER BY happened_at DESC LIMIT %d', $this->table, max(1, $limit)), ['account' => $account]) as $row) {
            $rows[] = ['id' => (string) $row['id'], 'title' => (string) $row['title'], 'text' => (string) $row['text']];
        }

        return $rows;
    }

    public function sense(string $id, array $vector, string $model): void
    {
        $this->connection->executeStatement(\sprintf('UPDATE %s SET embedding = CAST(:vector AS halfvec), model = :model WHERE id = :id', $this->table), ['id' => $id, 'vector' => self::literal($vector), 'model' => mb_substr($model, 0, 64)]);
    }

    public function search(string $account, ChunkQuery $query): array
    {
        $filters = 'account_id = :account';
        $parameters = ['account' => $account];
        $types = [];

        if (null !== $query->sources) {
            if ([] === $query->sources) {
                return [];
            }

            $filters .= ' AND source IN (:sources)';
            $parameters['sources'] = $query->sources;
            $types['sources'] = ArrayParameterType::STRING;
        }

        if (null !== $query->since) {
            $filters .= ' AND happened_at >= :since';
            $parameters['since'] = $query->since->format(\DATE_ATOM);
        }

        $ranked = [];

        if ([] !== $query->words) {
            // Les mots ne gardent que des lettres et des chiffres : ils ne portent aucun opérateur.
            $words = array_map(static fn (string $word): string => (string) preg_replace('/[^\p{L}\p{N}]+/u', '', $word), $query->words);
            $words = array_values(array_filter($words, static fn (string $word): bool => '' !== $word));

            if ([] !== $words) {
                $parameters['query'] = $query->typed ? implode(' & ', $words).':*' : implode(' | ', $words);
                $parameters['configuration'] = $this->textSearch;
                $ranked[] = \sprintf('SELECT id, row_number() OVER (ORDER BY ts_rank_cd(words, q, 1) DESC) AS place, CAST(NULL AS float) AS near, true AS by_words FROM %s, to_tsquery(CAST(:configuration AS regconfig), :query) q WHERE %s AND words @@ q ORDER BY ts_rank_cd(words, q, 1) DESC LIMIT %d', $this->table, $filters, self::RANKED);
            }
        }

        if (null !== $query->vector && [] !== $query->vector) {
            $dimensions = max(16, min(\count($query->vector), $query->dimensions));
            $parameters['vector'] = self::literal(\array_slice($query->vector, 0, $dimensions));
            $near = \sprintf('CAST(subvector(embedding, 1, %1$d) AS halfvec(%1$d)) <=> CAST(:vector AS halfvec(%1$d))', $dimensions);
            $ranked[] = \sprintf('SELECT id, row_number() OVER (ORDER BY %2$s) AS place, CAST(%2$s AS float) AS near, false AS by_words FROM %1$s WHERE %3$s AND embedding IS NOT NULL ORDER BY %2$s LIMIT %4$d', $this->table, $near, $filters, self::RANKED);
        }

        if ([] === $ranked) {
            return [];
        }

        $sql = \sprintf(
            'WITH ranked AS (%s), fused AS (SELECT id, SUM(1.0 / (%d + place)) AS score, MIN(near) AS near, BOOL_OR(by_words) AS by_words FROM ranked GROUP BY id)'
            .' SELECT c.source, c.source_id, c.part, c.happened_at, c.title, c.text, f.score, f.near, f.by_words FROM fused f JOIN %s c ON c.id = f.id ORDER BY f.score DESC, c.happened_at DESC LIMIT %d',
            implode(' UNION ALL ', array_map(static fn (string $one): string => '('.$one.')', $ranked)),
            self::RANKED,
            $this->table,
            max(1, $query->limit),
        );
        $hits = [];

        foreach ($this->connection->fetchAllAssociative($sql, $parameters, $types) as $row) {
            $hits[] = new MemoryHit(
                (string) $row['source'],
                (string) $row['source_id'],
                (int) $row['part'],
                new \DateTimeImmutable((string) $row['happened_at']),
                (string) $row['title'],
                (string) $row['text'],
                (float) $row['score'],
                null === $row['near'] ? null : (float) $row['near'],
                true === $row['by_words'] || 't' === $row['by_words'] || 1 === $row['by_words'] || '1' === $row['by_words'],
            );
        }

        return $hits;
    }

    public function counts(string $account): array
    {
        $row = $this->connection->fetchAssociative(\sprintf('SELECT count(*) AS chunks, count(embedding) AS sensed, count(*) FILTER (WHERE by_sense AND embedding IS NULL) AS awaiting FROM %s WHERE account_id = :account', $this->table), ['account' => $account]) ?: [];

        return ['chunks' => (int) ($row['chunks'] ?? 0), 'sensed' => (int) ($row['sensed'] ?? 0), 'awaiting' => (int) ($row['awaiting'] ?? 0)];
    }

    /**
     * @param list<float> $vector
     */
    private static function literal(array $vector): string
    {
        return '['.implode(',', array_map(static fn (float $x): string => rtrim(rtrim(\sprintf('%.6F', $x), '0'), '.') ?: '0', $vector)).']';
    }

    /** Vrai pour un nom de table ou de configuration de recherche qui s'écrit sans guillemets dans le SQL. */
    public static function isName(string $name): bool
    {
        return 1 === preg_match('/^[a-z_][a-z0-9_]{0,62}$/', $name);
    }

    private static function checkName(string $name): void
    {
        if (!self::isName($name)) {
            throw new \InvalidArgumentException(\sprintf('Un nom de table ou de configuration de recherche s\'écrit en lettres minuscules, chiffres et « _ » : « %s ».', $name));
        }
    }
}
