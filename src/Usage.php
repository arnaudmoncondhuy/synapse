<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Ce qu'un appel a consommé, rangé comme les fournisseurs le facturent.
 *
 * Les fournisseurs ne comptent pas de la même façon : l'un range les tokens servis par le cache
 * dans l'entrée, l'autre à côté. Une fois traduits ici, les cinq comptes sont disjoints, et
 * chacun se paie à son propre prix. Les recherches sur internet se comptent à part, à l'unité.
 */
final readonly class Usage
{
    /**
     * @param int $input      envoyé au modèle, et ni lu ni écrit dans le cache
     * @param int $cacheRead  envoyé au modèle, et servi par le cache du fournisseur
     * @param int $cacheWrite envoyé au modèle, et écrit dans le cache pour les appels suivants
     * @param int $output     écrit par le modèle, réflexion exclue
     * @param int $thinking   écrit par le modèle en réfléchissant
     * @param int $searches   recherches sur internet faites par le fournisseur pendant l'appel,
     *                        facturées à part
     */
    public function __construct(
        public int $input = 0,
        public int $cacheRead = 0,
        public int $cacheWrite = 0,
        public int $output = 0,
        public int $thinking = 0,
        public int $searches = 0,
    ) {
        foreach ([$input, $cacheRead, $cacheWrite, $output, $thinking, $searches] as $count) {
            if ($count < 0) {
                throw new \InvalidArgumentException('Un compte de consommation ne peut pas être négatif.');
            }
        }
    }
}
