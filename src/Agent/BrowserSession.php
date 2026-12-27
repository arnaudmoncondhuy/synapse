<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Agent;

/**
 * Une séance du navigateur ({@see WebBrowser}) : une ligne par demande, une ligne par réponse. Elle
 * finit avec cet objet.
 */
final class BrowserSession
{
    /** La plus grande réponse lue, en octets. */
    private const int MOST = 2_000_000;

    /** Vrai quand le navigateur a mis fin à la séance, ou l'a refusée. */
    public private(set) bool $closed = false;

    /** @var resource|null */
    private $connection;

    /**
     * @param resource $connection
     */
    public function __construct(
        $connection,
        private readonly float $timeout,
    ) {
        $this->connection = $connection;
    }

    public function __destruct()
    {
        $this->close();
    }

    /**
     * @param array{open: string}|array{touch: int}|array{scroll: 'down'|'up'} $request
     *
     * @return array<mixed> la réponse telle que browser/service.py la décrit ; « error » seul quand la demande n'aboutit pas
     *
     * @throws PageNotRead quand le navigateur ne répond plus
     */
    public function ask(array $request): array
    {
        if ($this->closed || null === $this->connection) {
            throw new PageNotRead(WebBrowser::DOWN);
        }

        // Un navigateur occupé a déjà répondu et raccroché : sa réponse se lit même si l'envoi échoue.
        @fwrite($this->connection, json_encode($request, \JSON_THROW_ON_ERROR | \JSON_INVALID_UTF8_SUBSTITUTE)."\n");
        $answer = json_decode($this->line($this->connection), true);

        if (!\is_array($answer)) {
            $this->closed = true;

            throw new PageNotRead(WebBrowser::DOWN);
        }

        $this->closed = true === ($answer['closed'] ?? null);

        return $answer;
    }

    /**
     * Rend le navigateur à la séance suivante.
     */
    public function close(): void
    {
        if (null !== $this->connection) {
            fclose($this->connection);
            $this->connection = null;
        }
    }

    /**
     * @param resource $connection
     */
    private function line($connection): string
    {
        stream_set_blocking($connection, false);
        $until = microtime(true) + $this->timeout;
        $line = '';

        while (!str_ends_with($line, "\n") && !feof($connection) && \strlen($line) < self::MOST) {
            $left = $until - microtime(true);

            if ($left <= 0) {
                return '';
            }

            $read = [$connection];
            $write = $except = [];

            if (@stream_select($read, $write, $except, (int) $left, (int) (fmod($left, 1) * 1_000_000))) {
                $line .= (string) @fread($connection, 65_536);
            }
        }

        return $line;
    }
}
