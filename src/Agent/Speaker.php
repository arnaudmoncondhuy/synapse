<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Agent;

use ArnaudMoncondhuy\Synapse\CallContext;
use ArnaudMoncondhuy\Synapse\Capability;
use ArnaudMoncondhuy\Synapse\Gateway\Gateway;
use ArnaudMoncondhuy\Synapse\Purpose;
use ArnaudMoncondhuy\Synapse\Speakable;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Result\BinaryResult;
use Symfony\AI\Platform\Result\MultiPartResult;
use Symfony\AI\Platform\Result\ResultInterface;

/**
 * Lit un texte à voix haute, par un modèle qui parle.
 *
 * L'appel passe par la porte sous l'usage que l'application a nommé pour la voix : il se compte
 * au journal et tombe sous les plafonds comme tout autre. Le texte perd d'abord ce qui ne se
 * prononce pas, puis se coupe à {@see self::LONGEST} caractères.
 */
final readonly class Speaker
{
    public const int LONGEST = 400;

    /** Le débit d'un son brut dont le type ne dit rien. */
    private const int DEFAULT_RATE = 24000;

    public function __construct(
        private Gateway $gateway,
        private Purpose $purpose,
    ) {
    }

    /**
     * @return string|null les octets d'un fichier WAV, ou nul quand il n'y a rien à dire
     *
     * @throws \RuntimeException quand le modèle ne rend pas de son
     */
    public function say(string $text, CallContext $context = new CallContext()): ?string
    {
        $text = mb_substr(Speakable::of($text), 0, self::LONGEST);

        if ('' === trim($text)) {
            return null;
        }

        $sound = self::soundOf($this->gateway->ask($this->purpose, new MessageBag(Message::ofUser($text)), [], $context, [Capability::SpeechOutput]));

        if (null === $sound) {
            throw new \RuntimeException('Le modèle n\'a pas rendu de son.');
        }

        $type = strtolower($sound->getMimeType() ?? '');

        return str_contains($type, 'wav') ? $sound->getContent() : self::wav($sound->getContent(), $type);
    }

    private static function soundOf(ResultInterface $result): ?BinaryResult
    {
        if ($result instanceof BinaryResult) {
            return $result;
        }

        if ($result instanceof MultiPartResult) {
            foreach ($result->getContent() as $part) {
                if ($part instanceof BinaryResult) {
                    return $part;
                }
            }
        }

        return null;
    }

    /**
     * Un son brut de 16 bits sur une voie reçoit l'en-tête qui en fait un fichier WAV, que le
     * navigateur joue tel quel ; son débit se lit dans son type.
     */
    private static function wav(string $pcm, string $type): string
    {
        $rate = 1 === preg_match('/rate=(\d+)/', $type, $found) ? (int) $found[1] : self::DEFAULT_RATE;
        $size = \strlen($pcm);

        return 'RIFF'.pack('V', 36 + $size).'WAVEfmt '.pack('VvvVVvv', 16, 1, 1, $rate, $rate * 2, 2, 16).'data'.pack('V', $size).$pcm;
    }
}
