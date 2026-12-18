<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Une exception dont le message est écrit pour être lu : une fiche introuvable, une date à
 * préciser. Levée par un outil, elle est redite telle quelle au modèle, derrière « Rien n'a été
 * fait » ; elle se lève donc avant que l'outil écrive quoi que ce soit.
 *
 * Toute autre exception est une panne, dont le message ne sort pas.
 */
interface ToldFailure extends \Throwable
{
}
