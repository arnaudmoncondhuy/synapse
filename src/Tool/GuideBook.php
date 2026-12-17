<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tool;

/**
 * Les fiches de méthode d'une application : un fichier Markdown par fiche, dans un dossier. Le nom
 * du fichier est le nom de la fiche ; sa première ligne dit quand l'ouvrir.
 */
final readonly class GuideBook
{
    public function __construct(
        private ?string $directory,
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
            $handle = fopen($file, 'r');
            $first = false === $handle ? false : fgets($handle);

            if (false !== $handle) {
                fclose($handle);
            }

            $index[basename($file, '.md')] = trim(ltrim((string) $first, '# '));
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

        return is_file($file) ? (string) file_get_contents($file) : null;
    }
}
