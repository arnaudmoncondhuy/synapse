<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Ce qu'un réveil à deux étages remet à l'application : un mot à dire, ou une question à poser.
 */
final readonly class WakeWord
{
    /** De combien de choses une parole parle au plus. */
    public const int ABOUT = 10;

    /** La longueur la plus grande de ce qui nomme une chose, en octets. */
    public const int ABOUT_LENGTH = 190;

    /**
     * @param WakeGesture             $gesture « say » ou « ask »
     * @param string                  $text    ce que l'assistant dit ou demande
     * @param string                  $why     pourquoi, en une phrase, pour qui relira ses réveils
     * @param list<string>            $choices pour une question, les réponses probables
     * @param \DateTimeImmutable|null $ringAt  quand le mot doit sonner sur son téléphone : nul, tout de suite ; sinon le début de sa journée, quand le mot est dit la nuit ou avant
     * @param list<string>            $about   ce dont parle le mot, tel que la réflexion l'a nommé : l'identifiant de chaque chose, ou une étiquette de quelques mots quand elle n'en a pas ; le paquet ne sait pas ce qui existe, l'application le vérifie
     * @param bool                    $ring    pour un mot dit : la réflexion veut que le téléphone sonne ; faux, le mot s'affiche sans sonner
     */
    public function __construct(
        public WakeGesture $gesture,
        public string $text,
        public string $why = '',
        public array $choices = [],
        public ?\DateTimeImmutable $ringAt = null,
        public array $about = [],
        public bool $ring = true,
    ) {
        if (!\in_array($gesture, [WakeGesture::Say, WakeGesture::Ask], true)) {
            throw new \InvalidArgumentException('Un mot remis dit ou demande : un mot gardé se remet quand il sonne.');
        }
    }
}
