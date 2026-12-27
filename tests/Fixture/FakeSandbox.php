<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture;

/**
 * Un faux bac à sable, dans son propre processus, le temps d'un essai.
 */
final class FakeSandbox
{
    public readonly string $socket;

    /** @var resource */
    private $process;

    public function __construct()
    {
        $this->socket = sys_get_temp_dir().'/synapse-sandbox-'.bin2hex(random_bytes(6));
        $process = proc_open([\PHP_BINARY, __DIR__.'/code-sandbox.php', $this->socket], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        $this->process = false === $process ? throw new \LogicException('Le faux bac à sable ne démarre pas.') : $process;

        for ($i = 0; $i < 200 && !file_exists($this->socket); ++$i) {
            usleep(20_000);
        }
    }

    public function stop(): void
    {
        proc_terminate($this->process);
        proc_close($this->process);
        @unlink($this->socket);
    }

    /**
     * Le code qui fait répondre ceci au faux bac à sable.
     *
     * @param array<string, string> $files
     * @param array<string, mixed>  $more
     */
    public static function answering(string $stdout, array $files = [], array $more = []): string
    {
        return (string) json_encode($more + [
            'stdout' => $stdout,
            'stderr' => '',
            'exit_code' => 0,
            'stopped' => null,
            'files' => array_map(static fn (string $name, string $content): array => ['name' => $name, 'content' => base64_encode($content)], array_keys($files), $files),
            'ignored' => [],
        ], \JSON_UNESCAPED_UNICODE);
    }
}
