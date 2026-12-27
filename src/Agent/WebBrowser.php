<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Agent;

/**
 * Le navigateur qui ouvre de vraies pages : un service à part, joint par une prise Unix
 * (browser/service.py). Une connexion est une séance, et il n'en tient qu'une à la fois.
 */
final readonly class WebBrowser
{
    /** Le nom de l'outil qui fait lire une page. */
    public const string TOOL = 'browse_web';

    /** Ce que la personne lit de la lecture d'une page, avant sa première étape et quand elle échoue. */
    public const string STEP = 'Lecture d\'une page web';

    /** Le plus long qu'une demande s'attend, en secondes : la page arrive, puis se lit. */
    public const float TIMEOUT = 60.0;

    /** Ce que le navigateur attend avant un second essai, en secondes. */
    public const float PAUSE = 2.0;

    public const string DOWN = 'le navigateur, qui ouvre les pages, ne répond pas. Réponds sans lui, et dis à la personne que la page n\'a pas pu être vérifiée.';

    public function __construct(
        private ?string $socket,
        private float $timeout = self::TIMEOUT,
        private float $pause = self::PAUSE,
    ) {
    }

    /**
     * Si l'application a dit où est le navigateur.
     */
    public function placed(): bool
    {
        return null !== $this->socket && '' !== $this->socket;
    }

    /**
     * Ouvre une séance et sa première page. Un navigateur occupé, ou dont le relais n'est pas encore
     * prêt, s'essaie une seconde fois.
     *
     * @return array{BrowserSession, array<mixed>} la séance, et la réponse du navigateur
     *
     * @throws PageNotRead
     */
    public function open(string $address): array
    {
        [$session, $answer] = $this->attempt($address);

        if ($session->closed) {
            usleep((int) ($this->pause * 1_000_000));
            [$session, $answer] = $this->attempt($address);
        }

        if (\is_string($answer['error'] ?? null)) {
            $session->close();

            throw new PageNotRead($session->closed ? \sprintf('le navigateur, qui ouvre les pages, n\'est pas disponible. %s Réponds sans lui, et dis à la personne que la page n\'a pas pu être vérifiée.', $answer['error']) : $answer['error']);
        }

        return [$session, $answer];
    }

    /**
     * Si le service répond, Chromium et son relais compris. Un navigateur occupé répond.
     */
    public function answers(): bool
    {
        try {
            $session = $this->connect();
            // Sans adresse valable, le service lance Chromium, joint son relais, puis refuse d'ouvrir.
            $answer = $session->ask(['open' => '']);
        } catch (PageNotRead) {
            return false;
        }

        $session->close();

        return !$session->closed || str_contains(\is_string($answer['error'] ?? null) ? $answer['error'] : '', 'occupé');
    }

    /**
     * @return array{BrowserSession, array<mixed>}
     */
    private function attempt(string $address): array
    {
        $session = $this->connect();

        return [$session, $session->ask(['open' => $address])];
    }

    private function connect(): BrowserSession
    {
        $connection = $this->placed() ? @stream_socket_client('unix://'.$this->socket) : false;

        return false === $connection ? throw new PageNotRead(self::DOWN) : new BrowserSession($connection, $this->timeout);
    }
}
