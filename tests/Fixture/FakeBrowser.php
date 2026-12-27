<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture;

/**
 * Un faux navigateur, dans son propre processus, le temps d'un essai.
 */
final class FakeBrowser
{
    /** Une image d'un point, comme le navigateur en rend. */
    public const string IMAGE = '/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAAgGBgcGBQgHBwcJCQgKDBQNDAsLDBkSEw8UHRofHh0aHBwgJC4nICIsIxwcKDcpLDAxNDQ0Hyc5PTgyPC4zNDL/wAALCAABAAEBAREA/8QAFAABAAAAAAAAAAAAAAAAAAAACf/EABQQAQAAAAAAAAAAAAAAAAAAAAD/2gAIAQEAAD8AVN//2Q==';

    public readonly string $socket;

    /** @var resource */
    private $process;

    public function __construct()
    {
        $this->socket = sys_get_temp_dir().'/synapse-browser-'.bin2hex(random_bytes(6));
        $this->will();
        $process = proc_open([\PHP_BINARY, __DIR__.'/browser.php', $this->socket], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        $this->process = false === $process ? throw new \LogicException('Le faux navigateur ne démarre pas.') : $process;

        for ($i = 0; $i < 200 && !file_exists($this->socket); ++$i) {
            usleep(20_000);
        }
    }

    public function stop(): void
    {
        proc_terminate($this->process);
        proc_close($this->process);
        array_map(unlink(...), glob($this->socket.'*') ?: []);
    }

    /**
     * Les réponses à venir, dans l'ordre ; nulle, il raccroche. Ce qu'il a reçu jusqu'ici s'oublie.
     *
     * @param array<string, mixed>|null ...$answers
     */
    public function will(?array ...$answers): void
    {
        $this->received();
        file_put_contents($this->socket.'.json', json_encode($answers));
        file_put_contents($this->socket.'.log', '');
    }

    /**
     * Ce qu'il a reçu, une ligne par demande, entre « séance » et « fin ».
     *
     * @return list<string>
     */
    public function received(): array
    {
        for ($i = 0; $i < 50; ++$i) {
            $lines = @file($this->socket.'.log', \FILE_IGNORE_NEW_LINES) ?: [];

            if ([] === $lines || 'fin' === end($lines)) {
                break;
            }

            usleep(10_000);
        }

        return array_map(static fn (string $line): string => (string) preg_replace('~\\\\/~', '/', $line), $lines);
    }

    /**
     * Une page telle que le navigateur la rend.
     *
     * @param list<array<string, mixed>> $elements
     * @param array<string, mixed>       $more
     *
     * @return array<string, mixed>
     */
    public static function page(string $url, string $text, array $elements = [], array $more = []): array
    {
        return $more + [
            'url' => $url,
            'title' => 'Atelier Dupont',
            'status' => 200,
            'refused' => false,
            'complete' => true,
            'floating' => '',
            'text' => $text,
            'more' => false,
            'elements' => $elements,
            'image' => self::IMAGE,
            'duration' => 0.1,
        ];
    }
}
