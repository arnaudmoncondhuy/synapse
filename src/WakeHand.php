<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Une main que l'application prête à la réflexion d'un réveil : un geste qui agit (écrire une note,
 * redater une échéance), présenté au modèle comme un outil. Le paquet le borne : quelques appels
 * par réflexion, une limite par jour quand les réglages en déclarent une (`ceilings.gestures.<nom>`),
 * jamais quand la personne l'a interdit ou veut être consultée, et jamais après un texte venu du
 * dehors sans accord.
 */
interface WakeHand
{
    /**
     * Son nom d'outil, tel que le modèle le voit : des minuscules, des chiffres et « _ ».
     */
    public function name(): string;

    /**
     * Ce que le modèle lit de l'outil.
     */
    public function description(): string;

    /**
     * Ses paramètres, en schéma JSON.
     *
     * @return array<string, mixed>
     */
    public function parameters(): array;

    /**
     * Ce que la consigne de la réflexion dit en plus quand cette main est prêtée ; vide : rien.
     */
    public function instructions(): string;

    /**
     * Ce que la consigne du premier tri dit en plus quand cette main est prêtée ; vide : rien.
     */
    public function triage(): string;

    /**
     * Fait le geste pour cette personne. L'application vérifie ce qu'on lui demande et peut refuser.
     *
     * @param array<string, mixed> $arguments
     */
    public function call(string $account, array $arguments, \DateTimeImmutable $now): HandResult;
}
