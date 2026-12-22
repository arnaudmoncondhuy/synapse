<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Conversation;

/**
 * Un fichier ne se joint pas à la discussion : son type n'est pas admis, ou il pèse trop. Son
 * message est une phrase à montrer telle quelle à la personne.
 */
final class FileRefused extends \RuntimeException
{
}
