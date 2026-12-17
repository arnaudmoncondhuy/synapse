<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Là où se rangent les versions des réglages.
 *
 * Le paquet en livre un en base, par Doctrine ; une application le remplace en déclarant son
 * propre service sous ce nom. Il ne juge pas ce qu'on lui confie : c'est le rôle de
 * {@see Editing\SettingsEditor}, seul chemin pour enregistrer.
 */
interface SettingsStore
{
    /**
     * La dernière version enregistrée, ou nulle si aucune ne l'a encore été.
     */
    public function current(): ?SettingsVersion;

    public function add(SettingsVersion $version): void;

    /**
     * Les versions, de la plus récente à la plus ancienne.
     *
     * @return list<SettingsVersion>
     */
    public function history(int $limit = 50): array;
}
