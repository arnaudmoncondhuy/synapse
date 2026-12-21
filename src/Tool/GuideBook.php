<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tool;

use ArnaudMoncondhuy\Synapse\ServerWording;

/**
 * Les fiches de méthode d'une application : un fichier Markdown par fiche, dans un dossier. Le nom
 * du fichier est le nom de la fiche. Ce qui dit quand l'ouvrir est sa ligne `when:` quand elle
 * commence par un en-tête entre deux lignes `---` (avec `title:`, par exemple), sa première ligne
 * sinon. Les mots que l'application remplace ({@see ServerWording}) le sont à la lecture.
 */
final readonly class GuideBook
{
    public function __construct(
        private ?string $directory,
        private ?ServerWording $wording = null,
    ) {
    }

    /**
     * Les fiches, par nom, avec la ligne qui dit quand les ouvrir.
     *
     * @return array<string, string>
     */
    public function index(): array
    {
        if (null === $this->directory || !is_dir($this->directory)) {
            return [];
        }

        $index = [];

        foreach (glob($this->directory.'/*.md') ?: [] as $file) {
            $index[basename($file, '.md')] = strtr(self::whenOf((string) file_get_contents($file)), $this->wording?->words() ?? []);
        }

        ksort($index);

        return $index;
    }

    public function read(string $name): ?string
    {
        if (null === $this->directory || 1 !== preg_match('/^[a-z0-9][a-z0-9_-]*$/', $name)) {
            return null;
        }

        $file = $this->directory.'/'.$name.'.md';

        return is_file($file) ? strtr((string) file_get_contents($file), $this->wording?->words() ?? []) : null;
    }

    private static function whenOf(string $text): string
    {
        if (1 === preg_match('/\A---\R(.*?)\R---\R/s', $text, $header) && 1 === preg_match('/^when:\s*(.+)$/m', $header[1], $when)) {
            return trim($when[1], " \t\"'");
        }

        return trim(ltrim(strtok($text, "\n") ?: '', '# '));
    }
}
