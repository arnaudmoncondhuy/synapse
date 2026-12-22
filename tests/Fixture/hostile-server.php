<?php

declare(strict_types=1);

// Un serveur HTTP réel et malveillant, servi par « php -S » pour les essais du client gardé.

switch (parse_url((string) $_SERVER['REQUEST_URI'], \PHP_URL_PATH)) {
    case '/redirect':
        header('Location: http://'.$_SERVER['HTTP_HOST'].'/secret', true, 302);
        break;
    case '/big':
        for ($i = 0; $i < 400; ++$i) {
            echo str_repeat('a', 65_536);
            flush();
        }
        break;
    case '/slow':
        for ($i = 0; $i < 50; ++$i) {
            echo 'a';
            flush();
            usleep(100_000);
        }
        break;
    default:
        echo 'hôte '.$_SERVER['HTTP_HOST'];
}
