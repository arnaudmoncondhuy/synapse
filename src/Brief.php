<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Les morceaux nommés dont l'application assemble ce qu'elle donne à lire au modèle, pour que le
 * journal dise, par appel, ce qui a été lu : le nom et la taille de chaque morceau, jamais son
 * texte, et la part qu'aucun morceau ne décrit.
 *
 * L'application nomme un morceau là où elle l'écrit : {@see part()} rend le texte tel quel, à
 * poser dans la consigne. La porte retrouve ensuite chaque morceau dans ce qui part
 * ({@see readIn()}) ; un texte qu'aucun morceau ne couvre compte comme non décrit, et c'est lui
 * que la carte signale. Un morceau se nomme dans sa forme finale : un texte retouché après coup
 * (un nom remplacé, un secret masqué) n'est plus retrouvé ; les blancs qui l'entourent, eux, ne
 * comptent pas, car qui assemble la consigne les retire souvent. Un morceau ne se nomme pas à
 * l'intérieur d'un autre : il y compterait deux fois ; on nomme le texte qui l'entoure à part.
 *
 * Les morceaux vivent le temps d'un passage (une page, une commande, un message) et s'oublient
 * au suivant ({@see reset()}). Au-delà de {@see KEPT} morceaux ou de {@see KEPT_BYTES} octets,
 * les plus anciens s'oublient. Un texte de moins de {@see SHORTEST} octets ne se garde pas : trop
 * court, il se retrouverait partout.
 */
final class Brief
{
    public const int NAME_LENGTH = 64;
    public const int SHORTEST = 8;
    public const int KEPT = 128;
    public const int KEPT_BYTES = 4_000_000;

    /**
     * Le début des noms que Synapse pose lui-même : ses propres consignes, ce qu'un outil a rendu,
     * une réponse d'avant, un fichier joint.
     */
    public const string OWN = 'synapse:';

    /** @var array<string, array{name: string, text: string, signs: int, count: ?int}> */
    private array $parts = [];

    private int $bytes = 0;

    /**
     * Nomme un morceau et le rend tel quel. Le même texte nommé deux fois ne compte qu'une fois,
     * avec le dernier nombre d'éléments dit.
     *
     * @param ?int $count les éléments qu'il porte (douze notes), quand ce nombre parle
     */
    public function part(string $name, string $text, ?int $count = null): string
    {
        $name = mb_substr(trim($name), 0, self::NAME_LENGTH);
        $kept = trim($text);

        if ('' === $name || \strlen($kept) < self::SHORTEST) {
            return $text;
        }

        $key = $name."\0".hash('xxh128', $kept);

        if (isset($this->parts[$key])) {
            $this->bytes -= \strlen($this->parts[$key]['text']);
            unset($this->parts[$key]);
        }

        $this->parts[$key] = ['name' => $name, 'text' => $kept, 'signs' => mb_strlen($kept), 'count' => null === $count ? null : max(0, $count)];
        $this->bytes += \strlen($kept);

        while (\count($this->parts) > self::KEPT || ($this->bytes > self::KEPT_BYTES && \count($this->parts) > 1)) {
            $oldest = array_key_first($this->parts);
            $this->bytes -= \strlen($this->parts[$oldest]['text']);
            unset($this->parts[$oldest]);
        }

        return $text;
    }

    /**
     * Nomme un morceau que Synapse écrit lui-même : ses propres consignes, ou ce qu'il sait nommer
     * mieux que l'application (la consigne d'une main, par le nom de la main).
     */
    public function own(string $name, string $text, ?int $count = null): string
    {
        return $this->part(self::OWN.$name, $text, $count);
    }

    /**
     * Si un morceau nommé porte exactement ce texte, blancs du bord à part.
     */
    public function names(string $text): bool
    {
        return array_any($this->parts, static fn (array $part): bool => $part['text'] === trim($text));
    }

    /**
     * Ce que ces textes, partis ensemble, portent de morceaux nommés : chaque morceau autant de
     * fois qu'il y paraît, dans l'ordre de sa première place, puis les signes couverts et ceux
     * qui ne le sont pas. Les blancs qui ne font que séparer deux morceaux ne comptent pas.
     *
     * @param list<string> $texts
     */
    public function readIn(array $texts): BriefReading
    {
        /** @var array<string, array{signs: int, count: ?int, at: array{int, int}}> $found */
        $found = [];
        $described = 0;
        $undescribed = 0;

        foreach ($texts as $index => $text) {
            if ('' === $text) {
                continue;
            }

            $spans = [];

            foreach ($this->parts as $part) {
                $length = \strlen($part['text']);
                $offset = 0;

                while (false !== ($at = strpos($text, $part['text'], $offset))) {
                    $spans[] = [$at, $at + $length];
                    $earlier = $found[$part['name']] ?? null;
                    $found[$part['name']] = [
                        'signs' => ($earlier['signs'] ?? 0) + $part['signs'],
                        'count' => null === $part['count'] ? ($earlier['count'] ?? null) : ($earlier['count'] ?? 0) + $part['count'],
                        'at' => null === $earlier ? [$index, $at] : min($earlier['at'], [$index, $at]),
                    ];
                    $offset = $at + $length;
                }
            }

            [$covered, $left] = self::split($text, $spans);
            $described += $covered;
            $undescribed += $left;
        }

        uasort($found, static fn (array $one, array $other): int => $one['at'] <=> $other['at']);

        $pieces = [];

        foreach ($found as $name => $piece) {
            $pieces[] = new BriefPiece($name, $piece['signs'], $piece['count']);
        }

        return new BriefReading($pieces, $described, $undescribed);
    }

    /**
     * Oublie tout : d'un passage à l'autre d'un même processus, rien ne doit rester.
     */
    public function reset(): void
    {
        $this->parts = [];
        $this->bytes = 0;
    }

    /**
     * Les signes de ce texte que ces plages couvrent, puis ceux qu'elles laissent ; un reste fait
     * seulement de blancs ne compte pas, et les blancs au bord d'un reste non plus.
     *
     * @param list<array{int, int}> $spans
     *
     * @return array{int, int}
     */
    private static function split(string $text, array $spans): array
    {
        usort($spans, static fn (array $one, array $other): int => $one <=> $other);

        $covered = 0;
        $left = 0;
        $cursor = 0;

        foreach ($spans as [$start, $end]) {
            if ($end <= $cursor) {
                continue;
            }

            $start = max($start, $cursor);
            $left += self::signsLeft(substr($text, $cursor, $start - $cursor));
            $covered += mb_strlen(substr($text, $start, $end - $start));
            $cursor = $end;
        }

        return [$covered, $left + self::signsLeft(substr($text, $cursor))];
    }

    private static function signsLeft(string $rest): int
    {
        return mb_strlen(trim($rest));
    }
}
