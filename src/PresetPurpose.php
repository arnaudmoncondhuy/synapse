<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Un usage qui demande, depuis le code, un préréglage de l'application plutôt que l'un des trois
 * de départ.
 *
 * Facultatif : le préréglage nommé ici sert l'usage quand les réglages le déclarent (`presets`) ;
 * sinon, le rôle de l'usage ({@see Purpose::role()}) le sert comme avant. Les réglages peuvent
 * en nommer un autre (`purposes.<usage>.preset`).
 */
interface PresetPurpose extends Purpose
{
    /**
     * Le nom du préréglage, tel que les réglages le déclarent sous `presets`, ou nul.
     */
    public function preset(): ?string;
}
