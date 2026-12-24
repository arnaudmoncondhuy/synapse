<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Un réveil à deux étages qui garde des mots pour plus tard : à une heure, ce jour-là ou un autre,
 * ou au départ d'un lieu. Un mot gardé sonne une seule fois, seul, sans que l'assistant se réveille,
 * et tombe à la fin de la journée où il devait sonner, quand ce dont il parle n'en a plus besoin, ou
 * quand la personne part la nuit.
 *
 * Facultatif : le réveil l'implémente en plus de {@see TwoStageWake}. Sans lui, la réflexion ne
 * peut pas garder de mot. L'application signale les départs ({@see Agent\Wake\TwoStageWaker::left()}).
 */
interface KeepsWords
{
    /**
     * La clé stable du lieu qui porte ce nom pour cette personne, ou nulle quand aucun lieu ne le porte.
     */
    public function place(string $account, string $name): ?string;

    /**
     * Pourquoi un mot ne peut pas parler de cette chose (inconnue, faite, secrète), ou nul quand il
     * peut : un mot qui en parle tombe quand elle n'en a plus besoin. Demandé pour chaque chose dont
     * il parle : le premier refus retient le mot.
     *
     * @param string $id son identifiant, ou une étiquette de quelques mots quand la réflexion ne lui en connaît pas
     */
    public function about(string $account, string $id): ?string;

    /**
     * Pourquoi ce mot gardé ne doit plus sonner (ce dont il parle est fait, son lieu a disparu), ou
     * nul quand il sonne encore.
     */
    public function falls(string $account, KeptWord $word, \DateTimeImmutable $now): ?string;

    /**
     * Fait sonner ces mots, ensemble : écrits dans la discussion, une seule fois sur son téléphone.
     *
     * @param non-empty-list<KeptWord> $words
     */
    public function ring(string $account, array $words): void;
}
