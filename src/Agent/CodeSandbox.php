<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Agent;

/**
 * Le bac à sable où un programme Python s'exécute : un service à part, joint par une prise Unix
 * (sandbox/service.py). Une connexion porte une demande et sa réponse ; les demandes font la queue.
 */
final readonly class CodeSandbox
{
    /** Le nom de l'outil qui y exécute du code. */
    public const string TOOL = 'run_code';

    /** Ce que la personne lit d'un passage, pendant qu'il se fait et dans le bilan de la réponse. */
    public const string STEP = 'Calcul en Python';

    /** Le plus long qu'un passage s'attend, en secondes : son tour dans la file, puis le programme. */
    public const float TIMEOUT = 35.0;

    /** Ce que pèsent au plus les fichiers d'une demande, en octets. */
    public const int MAX_FILES_SIZE = 5_000_000;

    public const string DOWN = 'le bac à sable, où le code s\'exécute, ne répond pas. Réponds sans lui, et dis à la personne que ton calcul n\'a pas pu être vérifié.';

    public const string LATE = 'le bac à sable, où le code s\'exécute, est trop occupé pour répondre. Réponds sans lui, et dis à la personne que ton calcul n\'a pas pu être vérifié.';

    public const string TOO_HEAVY = 'les fichiers demandés pèsent plus de 5 Mo.';

    /** La plus grande réponse lue, en octets. */
    private const int MOST = 10_000_000;

    /** Ce qui part ou se lit en une fois, en octets. */
    private const int CHUNK = 65_536;

    /**
     * @param string|null $socket  le chemin de la prise ; nul ou vide, il n'y a pas de bac à sable
     * @param float       $timeout le plus long qu'un passage s'attend, en secondes
     */
    public function __construct(
        private ?string $socket,
        private float $timeout = self::TIMEOUT,
    ) {
    }

    /**
     * Si l'application a dit où est le bac à sable.
     */
    public function placed(): bool
    {
        return null !== $this->socket && '' !== $this->socket;
    }

    /**
     * @param array<string, string> $files le contenu des fichiers à poser à côté du programme, par leur nom
     *
     * @throws CodeNotRun
     */
    public function run(string $code, array $files = []): CodeRun
    {
        if (array_sum(array_map(\strlen(...), $files)) > self::MAX_FILES_SIZE) {
            throw new CodeNotRun(self::TOO_HEAVY);
        }

        $sent = [];

        foreach ($files as $name => $content) {
            $sent[] = ['name' => (string) $name, 'content' => base64_encode($content)];
        }

        $answer = json_decode($this->exchange(json_encode(['code' => $code, 'files' => $sent], \JSON_THROW_ON_ERROR | \JSON_INVALID_UTF8_SUBSTITUTE)), true);

        if (!\is_array($answer)) {
            throw new CodeNotRun(self::DOWN);
        }

        if (\is_string($answer['error'] ?? null)) {
            throw new CodeNotRun('le bac à sable refuse la demande. '.$answer['error']);
        }

        $made = [];
        $ignored = [];

        foreach (\is_array($answer['files'] ?? null) ? $answer['files'] : [] as $file) {
            $content = \is_array($file) && \is_string($file['content'] ?? null) ? base64_decode($file['content'], true) : false;

            if (\is_array($file) && \is_string($file['name'] ?? null) && false !== $content) {
                $made[$file['name']] = $content;
            }
        }

        foreach (\is_array($answer['ignored'] ?? null) ? $answer['ignored'] : [] as $file) {
            if (\is_array($file) && \is_string($file['name'] ?? null) && \is_string($file['reason'] ?? null)) {
                $ignored[] = ['name' => $file['name'], 'reason' => $file['reason']];
            }
        }

        return new CodeRun(
            \is_string($answer['stdout'] ?? null) ? $answer['stdout'] : '',
            \is_string($answer['stderr'] ?? null) ? $answer['stderr'] : '',
            \is_int($answer['exit_code'] ?? null) ? $answer['exit_code'] : 0,
            \is_string($answer['stopped'] ?? null) ? $answer['stopped'] : null,
            $made,
            $ignored,
        );
    }

    /**
     * Envoie la demande, ferme son côté en écriture et lit la réponse, le tout dans le temps donné.
     */
    private function exchange(string $request): string
    {
        $connection = $this->placed() ? @stream_socket_client('unix://'.$this->socket) : false;

        if (false === $connection) {
            throw new CodeNotRun(self::DOWN);
        }

        stream_set_blocking($connection, false);
        $until = microtime(true) + $this->timeout;
        $sent = 0;
        $sending = true;
        $answer = '';

        try {
            while (true) {
                $left = $until - microtime(true);

                if ($left <= 0) {
                    throw new CodeNotRun(self::LATE);
                }

                $read = [$connection];
                $write = $sending ? [$connection] : [];
                $except = [];

                if (!@stream_select($read, $write, $except, (int) $left, (int) (fmod($left, 1) * 1_000_000))) {
                    continue;
                }

                if ([] !== $write) {
                    // Un service qui n'écoute plus a peut-être déjà répondu pourquoi : sa réponse se lit.
                    $written = @fwrite($connection, substr($request, $sent, self::CHUNK));
                    $sent = false === $written ? \strlen($request) : $sent + $written;

                    if ($sent >= \strlen($request)) {
                        $sending = false;
                        @stream_socket_shutdown($connection, \STREAM_SHUT_WR);
                    }
                }

                $piece = (string) @fread($connection, self::CHUNK);

                if ('' === $piece && feof($connection)) {
                    return $answer;
                }

                $answer .= $piece;

                if (\strlen($answer) > self::MOST) {
                    throw new CodeNotRun(self::DOWN);
                }
            }
        } finally {
            fclose($connection);
        }
    }
}
