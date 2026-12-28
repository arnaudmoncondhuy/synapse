<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Editing;

use ArnaudMoncondhuy\Synapse\Prompt;
use ArnaudMoncondhuy\Synapse\PromptRejected;
use ArnaudMoncondhuy\Synapse\Prompts;
use ArnaudMoncondhuy\Synapse\PromptStore;
use ArnaudMoncondhuy\Synapse\PromptVersion;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Le seul chemin pour enregistrer une consigne modifiée : il refuse un texte qui ne pourrait pas
 * servir, et garde chaque version. Un texte identique à celui du code rend la consigne au code.
 */
final readonly class PromptEditor
{
    public function __construct(
        private Prompts $prompts,
        private PromptStore $store,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param string $author qui enregistre : l'identifiant d'un compte, ou « console:… »
     *
     * @return ?PromptVersion nulle quand ce texte sert déjà
     *
     * @throws PromptRejected
     */
    public function save(Prompt $prompt, string $text, string $author, ?string $note = null): ?PromptVersion
    {
        $text = self::tidy($text);
        $faults = $prompt->faultsOf($text);

        if ([] !== $faults) {
            throw PromptRejected::of($faults);
        }

        return $this->add($prompt, $text === self::tidy($prompt->text) ? null : $text, $author, $note);
    }

    /**
     * Rend la consigne au texte du code.
     */
    public function restore(Prompt $prompt, string $author, ?string $note = null): ?PromptVersion
    {
        return $this->add($prompt, null, $author, $note);
    }

    /**
     * Le texte tel qu'il s'enregistre : un formulaire envoie ses fins de ligne à sa façon.
     */
    public static function tidy(string $text): string
    {
        return trim(str_replace(["\r\n", "\r"], "\n", $text));
    }

    private function add(Prompt $prompt, ?string $text, string $author, ?string $note): ?PromptVersion
    {
        $saved = $this->prompts->saved($prompt);

        if ($text === $saved?->text && (null === $saved || $saved->origin === $prompt->text)) {
            return null;
        }

        $version = new PromptVersion(Uuid::v7()->toRfc4122(), $prompt->name, $this->clock->now(), mb_substr($author, 0, 190), null === $note ? null : mb_substr($note, 0, 500), $text, $prompt->text);
        $this->store->add($version);

        return $version;
    }
}
