<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Web;

use ArnaudMoncondhuy\Synapse\Conversation;

/**
 * Un fil écrit en Markdown, pour que la personne le garde ou le transmette : son nom, puis chaque
 * message avec qui le dit et quand, ses pièces jointes nommées, les gestes acceptés ou refusés et
 * les pages trouvées sur internet.
 *
 * Rien n'y entre que la personne ne voit déjà à l'écran : ni la consigne, ni le détail des outils,
 * ni le contenu des pièces jointes.
 */
final class ThreadExport
{
    /**
     * @param list<Bubble> $bubbles
     */
    public static function markdown(Conversation $conversation, array $bubbles, \DateTimeImmutable $now): string
    {
        $title = '' === trim($conversation->title) ? 'Conversation sans titre' : $conversation->title;
        $lines = ['# '.self::line($title), '', \sprintf('_Exportée le %s, commencée le %s._', self::at($now), self::at($conversation->createdAt)), ''];

        foreach ($bubbles as $bubble) {
            if (Bubble::GESTURE === $bubble->role) {
                $lines[] = \sprintf('> %s : %s', true === $bubble->decided ? 'Geste accepté' : 'Geste refusé', self::line($bubble->text));
                $lines[] = '';

                continue;
            }

            $lines[] = \sprintf('## %s — %s', $bubble->mine() ? 'Vous' : 'Assistant', self::at($bubble->at));
            $lines[] = '';

            if ('' !== trim($bubble->text)) {
                $lines[] = trim($bubble->text);
                $lines[] = '';
            }

            if ([] !== $bubble->files) {
                $lines[] = 'Pièces jointes : '.implode(', ', array_map(static fn (BubbleFile $file): string => self::line('' === $file->name ? 'fichier' : $file->name), $bubble->files));
                $lines[] = '';
            }

            if ([] !== $bubble->sources) {
                $lines[] = 'Sources :';

                foreach ($bubble->sources as $source) {
                    $lines[] = \sprintf('- [%s](<%s>)', addcslashes(self::line($source->title), '[]'), str_replace(['<', '>'], ['%3C', '%3E'], $source->url));
                }

                $lines[] = '';
            }
        }

        return implode("\n", $lines);
    }

    /**
     * Le nom du fichier, tiré du nom du fil : des lettres sans accent, des chiffres et des tirets.
     */
    public static function fileName(Conversation $conversation): string
    {
        $ascii = (string) iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $conversation->title);
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($ascii)), '-');

        $slug = rtrim(substr($slug, 0, 60), '-');

        return ('' === $slug ? 'conversation' : $slug).'.md';
    }

    private static function line(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    private static function at(\DateTimeImmutable $at): string
    {
        return $at->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('d/m/Y à H:i');
    }
}
