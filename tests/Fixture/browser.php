<?php

declare(strict_types=1);

// Un faux navigateur, sur la prise donnée en argument. Il rend dans l'ordre les réponses écrites dans
// « <prise>.json », et note dans « <prise>.log » ce qu'il reçoit, une ligne par demande, plus une
// ligne « séance » à chaque connexion et « fin » quand elle se ferme. Nulle, une réponse raccroche.

$server = stream_socket_server('unix://'.$_SERVER['argv'][1]) ?: exit(1);

while ($connection = stream_socket_accept($server, -1)) {
    file_put_contents($_SERVER['argv'][1].'.log', "séance\n", \FILE_APPEND);

    while (false !== $request = fgets($connection)) {
        file_put_contents($_SERVER['argv'][1].'.log', $request, \FILE_APPEND);
        $answers = json_decode((string) file_get_contents($_SERVER['argv'][1].'.json'), true);
        $answer = array_shift($answers);
        file_put_contents($_SERVER['argv'][1].'.json', json_encode($answers));

        if (null === $answer) {
            break;
        }

        fwrite($connection, json_encode($answer)."\n");

        if (true === ($answer['closed'] ?? null)) {
            break;
        }
    }

    file_put_contents($_SERVER['argv'][1].'.log', "fin\n", \FILE_APPEND);
    fclose($connection);
}
