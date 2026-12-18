<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Demo;

use ArnaudMoncondhuy\Synapse\ImageStore;
use Symfony\Component\Uid\Uuid;

/**
 * Les images que l'assistant de la démo dessine, rangées dans un dossier et servies par la page
 * `/images/…`. La démo n'a qu'une personne : une application à plusieurs comptes sert chaque image
 * à la seule personne de sa conversation.
 */
final readonly class DemoImages implements ImageStore
{
    private const array EXTENSIONS = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'];

    public function __construct(
        private string $folder,
    ) {
    }

    public function keep(string $bytes, string $mimeType, string $prompt): string
    {
        $name = Uuid::v4()->toRfc4122().'.'.(self::EXTENSIONS[$mimeType] ?? 'png');

        if (!is_dir($this->folder)) {
            mkdir($this->folder, 0o775, true);
        }

        file_put_contents($this->folder.'/'.$name, $bytes);

        return '/images/'.$name;
    }

    /**
     * Le chemin d'une image rangée, ou nul pour un nom qui n'en désigne aucune.
     */
    public function path(string $name): ?string
    {
        $path = $this->folder.'/'.basename($name);

        return is_file($path) ? $path : null;
    }
}
