<?php

declare(strict_types=1);

// Un faux bac à sable, sur la prise donnée en argument. Le code reçu dit quoi répondre : un objet
// JSON est rendu tel quel, un mot joue une panne, « files » redit les fichiers reçus.

$server = stream_socket_server('unix://'.$_SERVER['argv'][1]) ?: exit(1);
$silent = [];

while ($connection = stream_socket_accept($server, -1)) {
    $request = json_decode((string) stream_get_contents($connection), true);
    $code = $request['code'] ?? '';

    if ('silent' === $code) {
        $silent[] = $connection;

        continue;
    }

    fwrite($connection, match ($code) {
        'empty' => '',
        'broken' => 'ce n\'est pas du JSON',
        'refused' => json_encode(['error' => 'Le code fait de 1 à 100000 octets.']),
        'print(6 * 7)' => json_encode(['stdout' => "42\n", 'stderr' => '', 'exit_code' => 0, 'stopped' => null, 'files' => [], 'ignored' => []]),
        'files' => json_encode(['stdout' => implode("\n", array_map(static fn (array $file): string => $file['name'].' = '.base64_decode($file['content']), $request['files'])), 'stderr' => '', 'exit_code' => 0, 'stopped' => null, 'files' => [], 'ignored' => []]),
        default => $code,
    });
    fclose($connection);
}
