<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Les clés des fournisseurs, quand l'application les garde elle-même (chiffrées en base, changées à
 * l'écran) au lieu de les écrire dans son environnement. L'application nomme son service sous
 * `synapse.ovh.keys` ou `synapse.vertex.keys` ; le même peut servir les deux.
 *
 * La clé est demandée à chaque appel à un modèle : un processus qui dure sert la nouvelle dès
 * qu'elle est enregistrée, à condition que le service relise son rangement à chaque demande. Le
 * paquet ne l'écrit nulle part, et ne reprend rien de l'erreur que le service lèverait, sauf le nom
 * de sa classe.
 */
interface ProviderKeys
{
    /**
     * @param string $platform la plateforme, sous le nom que les réglages lui donnent : `synapse.platform.ovh` ou `synapse.platform.vertexai`
     *
     * @return ?string la clé d'accès d'OVH, ou le texte JSON du compte de service de Google ; nul ou
     *                 vide quand l'application n'en a pas
     */
    public function key(string $platform): ?string;
}
