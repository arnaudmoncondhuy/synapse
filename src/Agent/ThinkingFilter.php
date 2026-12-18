<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Agent;

/**
 * Retire, au fil d'une réponse donnée en direct, ce que le modèle écrit entre balises de
 * réflexion : une balise coupée entre deux morceaux est retenue jusqu'au suivant. Un filtre sert
 * à une seule réponse.
 */
final class ThinkingFilter
{
    private const array OPEN = ['<think>', '<thinking>', '<reasoning>'];

    private string $carry = '';

    private ?string $closing = null;

    private bool $started = false;

    public function push(string $chunk): string
    {
        $this->carry .= $chunk;

        return $this->emit($this->consume(false));
    }

    public function flush(): string
    {
        return $this->emit($this->consume(true));
    }

    private function emit(string $out): string
    {
        if (!$this->started) {
            $out = ltrim($out);
            $this->started = '' !== $out;
        }

        return $out;
    }

    private function consume(bool $final): string
    {
        $out = '';

        while ('' !== $this->carry) {
            if (null !== $this->closing) {
                $at = stripos($this->carry, $this->closing);

                if (false !== $at) {
                    $this->carry = substr($this->carry, $at + \strlen($this->closing));
                    $this->closing = null;

                    continue;
                }

                $keep = $final ? 0 : self::partial($this->carry, [$this->closing]);
                $this->carry = $keep > 0 ? substr($this->carry, -$keep) : '';

                break;
            }

            $first = null;

            foreach (self::OPEN as $tag) {
                $at = stripos($this->carry, $tag);

                if (false !== $at && (null === $first || $at < $first[0])) {
                    $first = [$at, $tag];
                }
            }

            if (null !== $first) {
                $out .= substr($this->carry, 0, $first[0]);
                $this->carry = substr($this->carry, $first[0] + \strlen($first[1]));
                $this->closing = '</'.substr($first[1], 1);

                continue;
            }

            $keep = $final ? 0 : self::partial($this->carry, self::OPEN);
            $out .= substr($this->carry, 0, \strlen($this->carry) - $keep);
            $this->carry = $keep > 0 ? substr($this->carry, -$keep) : '';

            break;
        }

        return $out;
    }

    /**
     * La longueur du plus long bout de fin du texte qui commence l'une des balises.
     *
     * @param list<string> $tags
     */
    private static function partial(string $text, array $tags): int
    {
        $longest = 0;

        foreach ($tags as $tag) {
            for ($length = min(\strlen($text), \strlen($tag) - 1); $length > $longest; --$length) {
                if (0 === strcasecmp(substr($text, -$length), substr($tag, 0, $length))) {
                    $longest = $length;

                    break;
                }
            }
        }

        return $longest;
    }
}
