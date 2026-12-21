<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Une sorte de preuve, et le rang de fiabilité qu'elle donne au fait qu'elle prouve. Le paquet
 * connaît trois sortes ({@see EvidenceKinds}) ; l'application déclare les siennes — une note, un
 * mail, une habitude — dans `synapse.facts.evidence_kinds`.
 */
final readonly class EvidenceKind
{
    /**
     * @param string $name        son nom, en lettres minuscules, chiffres et « _ »
     * @param bool   $needsSource vrai quand une preuve de cette sorte désigne sa source (l'identifiant d'une note, d'un mail)
     * @param string $label       ce qu'elle est, en quelques mots lisibles
     */
    public function __construct(
        public string $name,
        public Reliability $rank,
        public bool $needsSource = false,
        public string $label = '',
    ) {
        if (1 !== preg_match('/^[a-z][a-z0-9_]{0,31}$/', $name)) {
            throw new \InvalidArgumentException(\sprintf('Une sorte de preuve se nomme en lettres minuscules, chiffres et « _ », 32 au plus : « %s ».', $name));
        }
    }
}
