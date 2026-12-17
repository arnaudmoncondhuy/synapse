<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Ce à quoi sert un appel au modèle : « lire une note », « répondre dans la discussion », par exemple.
 *
 * L'application déclare ses usages dans une énumération qui implémente cette interface, et la
 * nomme dans la clé `synapse.purposes`. Chaque appel en cite un : c'est par lui que le journal
 * range la dépense, qu'un plafond propre s'applique, et que le rôle du modèle se choisit.
 *
 * La valeur de chaque cas est son identité dans le journal : la renommer coupe l'historique.
 */
interface Purpose extends \BackedEnum
{
    /**
     * Le rôle de modèle que cet usage demande. Le modèle lui-même se règle dans la configuration.
     */
    public function role(): Role;
}
