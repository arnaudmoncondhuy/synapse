<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Une allure de réponse que la personne choisit pour un fil : « Rapide », « Précise ».
 *
 * L'allure nomme un rôle, jamais un modèle : son nom dit ce qu'on gagne, et le modèle qui tient
 * ce rôle se règle à part. Elle remplace, pour ce fil, le rôle de l'usage ; la zone des données
 * de l'usage, elle, reste la même.
 */
final readonly class Pace
{
    public const int KEY_LENGTH = 32;

    /**
     * @param non-empty-string $key        ce que le fil garde, et que le formulaire envoie
     * @param non-empty-string $label      ce que la personne lit
     * @param Role|null        $quick      le rôle d'un passage rapide, qui répond d'abord et passe la main au
     *                                     rôle de l'allure quand il le faut
     * @param bool             $quickTools le passage rapide peut se servir des outils ; sinon il les voit
     *                                     sans en exécuter aucun, et en appeler un passe la main
     */
    public function __construct(
        public string $key,
        public string $label,
        public Role $role,
        public ?Role $quick = null,
        public bool $quickTools = false,
    ) {
    }
}
