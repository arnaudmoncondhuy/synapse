<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Ce que l'API du téléphone montre des données que l'application a jointes à un message : elles
 * peuvent porter plus que ce qu'un écran doit recevoir.
 *
 * Facultatif : l'application déclare un service de cette interface. Sans lui, l'API rend les
 * données telles qu'elles sont gardées.
 */
interface ShownData
{
    /**
     * @param string       $message l'identifiant du message
     * @param array<mixed> $data    les données gardées avec lui, jamais vides
     *
     * @return array<mixed> ce qui se montre ; vide, le message n'en montre aucune
     */
    public function shown(Conversation $conversation, string $message, array $data): array;
}
