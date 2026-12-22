<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Schedule;

use ArnaudMoncondhuy\Synapse\Feature;
use ArnaudMoncondhuy\Synapse\Features;
use ArnaudMoncondhuy\Synapse\KeptWords;
use ArnaudMoncondhuy\Synapse\Planned;
use ArnaudMoncondhuy\Synapse\PlannedSource;

/**
 * Les mots que les réveils gardent pour une personne et qui sonneront encore : aucun quand elle a
 * coupé les réveils, ni celui dont la journée est finie.
 */
final readonly class PlannedWords implements PlannedSource
{
    public const string NAME = 'kept_word';

    /** Pourquoi le mot est tombé, dans son journal. */
    public const string STOPPED = 'la personne l\'a arrêté';

    private const int TITLE_LENGTH = 120;

    public function __construct(
        private KeptWords $words,
        private ?Features $features = null,
    ) {
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function planned(string $account, \DateTimeImmutable $now): iterable
    {
        if (false === $this->features?->enabled(Feature::Wakes, $account)) {
            return;
        }

        foreach ($this->words->waiting($account) as $word) {
            if ($word->until > $now) {
                yield new Planned(self::NAME, $word->id, self::title($word->text), $word->ringAt, leaving: $word->leaving, stoppable: true);
            }
        }
    }

    public function stop(string $account, string $id, \DateTimeImmutable $now): bool
    {
        foreach ($this->words->waiting($account) as $word) {
            if ($word->id === $id) {
                return $this->words->fall($id, $now, self::STOPPED);
            }
        }

        return false;
    }

    private static function title(string $text): string
    {
        $line = trim((string) preg_replace('/\s+/u', ' ', $text));

        return match (true) {
            '' === $line => 'Un mot gardé pour plus tard',
            mb_strlen($line) > self::TITLE_LENGTH => rtrim(mb_substr($line, 0, self::TITLE_LENGTH - 1)).'…',
            default => $line,
        };
    }
}
