<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Agent;

use ArnaudMoncondhuy\Synapse\Brief;
use ArnaudMoncondhuy\Synapse\CallContext;
use ArnaudMoncondhuy\Synapse\CallPatience;
use ArnaudMoncondhuy\Synapse\Capability;
use ArnaudMoncondhuy\Synapse\Gateway\Gateway;
use ArnaudMoncondhuy\Synapse\ModelUnavailable;
use ArnaudMoncondhuy\Synapse\Purpose;
use ArnaudMoncondhuy\Synapse\Speakable;
use ArnaudMoncondhuy\Synapse\Speech;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Result\BinaryResult;
use Symfony\AI\Platform\Result\MultiPartResult;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\TokenUsage\TokenUsageInterface;

/**
 * Lit un texte à voix haute, par un modèle qui parle.
 *
 * L'appel passe par la porte sous l'usage que l'application a nommé pour la voix : il se compte
 * au journal et tombe sous les plafonds comme tout autre. Le texte perd d'abord ce qui ne se
 * prononce pas, puis se coupe à {@see self::LONGEST} caractères.
 *
 * La voix suit un texte déjà affiché : chaque essai attend au plus {@see self::PATIENCE} secondes
 * (sur une plateforme qui lit {@see CallPatience}), et un appel qu'aucun modèle n'a pu servir se
 * refait {@see self::RETRIES} fois. La voix se règle avec le modèle, dans ses réglages (`voice`).
 */
final readonly class Speaker
{
    public const int LONGEST = 400;

    /** Ce qui se lit au plus du texte reçu, avant d'en retirer ce qui ne se prononce pas. */
    private const int READ = 4_000;

    public const float PATIENCE = 20.0;

    public const int RETRIES = 1;

    /** Le débit d'un son brut dont le type ne dit rien. */
    private const int DEFAULT_RATE = 24000;

    public function __construct(
        private Gateway $gateway,
        private Purpose $purpose,
        private ?CallPatience $patience = null,
        private Brief $brief = new Brief(),
    ) {
    }

    /**
     * @return string|null les octets d'un fichier WAV, ou nul quand il n'y a rien à dire
     *
     * @throws \RuntimeException quand le modèle ne rend pas de son
     */
    public function say(string $text, CallContext $context = new CallContext()): ?string
    {
        return $this->speak($text, $context)?->sound;
    }

    /**
     * Le son, avec le modèle qui a parlé et les tokens qu'il a comptés.
     *
     * @return Speech|null nul quand il n'y a rien à dire
     *
     * @throws \RuntimeException quand le modèle ne rend pas de son
     */
    public function speak(string $text, CallContext $context = new CallContext()): ?Speech
    {
        $text = mb_substr(Speakable::of(mb_substr($text, 0, self::READ)), 0, self::LONGEST);

        if ('' === trim($text)) {
            return null;
        }

        $result = $this->spoken($text, $context);
        $sound = self::soundOf($result);

        if (null === $sound) {
            throw new \RuntimeException('Le modèle n\'a pas rendu de son.');
        }

        $type = strtolower($sound->getMimeType() ?? '');
        $usage = $result->getMetadata()->get('token_usage');
        $model = $result->getMetadata()->get(Gateway::ANSWERED_BY);

        return new Speech(
            str_contains($type, 'wav') ? $sound->getContent() : self::wav($sound->getContent(), $type),
            \is_string($model) ? $model : '',
            $usage instanceof TokenUsageInterface ? $usage->getPromptTokens() ?? 0 : 0,
            $usage instanceof TokenUsageInterface ? $usage->getCompletionTokens() ?? 0 : 0,
        );
    }

    private function spoken(string $text, CallContext $context): ResultInterface
    {
        $ask = fn (): ResultInterface => $this->gateway->ask($this->purpose, new MessageBag(Message::ofUser($this->brief->own('Le texte à dire', $text))), [], $context, [Capability::SpeechOutput]);

        for ($tries = 0;; ++$tries) {
            try {
                return null === $this->patience ? $ask() : $this->patience->during(self::PATIENCE, $ask);
            } catch (ModelUnavailable $failure) {
                if ($tries >= self::RETRIES) {
                    throw $failure;
                }
            }
        }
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
