<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Ce qu'un réveil à deux étages remet à l'application : un mot à dire, ou une question à poser.
 */
final readonly class WakeWord
{
    /**
     * @param WakeGesture             $gesture « say » ou « ask »
     * @param string                  $text    ce que l'assistant dit ou demande
     * @param string                  $why     pourquoi, en une phrase, pour qui relira ses réveils
     * @param list<string>            $choices pour une question, les réponses probables
     * @param \DateTimeImmutable|null $ringAt  quand le mot doit sonner sur son téléphone : nul, tout de suite ; sinon le début de sa journée, quand le mot est dit la nuit ou avant
     */
    public function __construct(
        public WakeGesture $gesture,
        public string $text,
        public string $why = '',
        public array $choices = [],
        public ?\DateTimeImmutable $ringAt = null,
    ) {
        if (!\in_array($gesture, [WakeGesture::Say, WakeGesture::Ask], true)) {
            throw new \InvalidArgumentException('Un mot remis dit ou demande : un mot gardé se remet quand il sonne.');
        }
    }
}
