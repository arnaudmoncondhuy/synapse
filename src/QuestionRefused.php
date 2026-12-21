<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Une question qui ne se pose pas maintenant : son message dit pourquoi, au modèle comme à
 * l'application.
 */
final class QuestionRefused extends \RuntimeException implements ToldFailure
{
}
