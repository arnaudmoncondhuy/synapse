<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Poppler;

use ArnaudMoncondhuy\Synapse\FileText;
use Psr\Log\LoggerInterface;
use Symfony\Component\Process\Process;

/**
 * Le texte d'un fichier, sans IA : un PDF par pdftotext (poppler), un fichier de texte tel quel.
 *
 * Un PDF est écrit par n'importe qui : il se lit dans un processus à part, sans aucune variable de
 * l'environnement (les clés de l'application n'y sont pas), sous l'utilisateur « nobody » quand
 * l'application tourne en root, borné en mémoire, en temps, en pages et en taille de sortie. Le
 * fichier arrive par l'entrée du processus : rien de ce qu'il porte n'atteint la commande. Un PDF
 * scanné ne porte pas de texte : rien.
 *
 * Le texte rendu est en UTF-8, sans caractère de contrôle, sans espaces ni lignes vides en série,
 * et coupé (« … ») au-delà de la longueur réglée. Il faut symfony/process, et pdftotext sur le
 * serveur ; sans eux, un PDF ne se lit pas, et un avertissement le dit.
 */
final readonly class PopplerFileText implements FileText
{
    public const int PAGES = 30;

    public const int LENGTH = 30_000;

    public const int SECONDS = 5;

    /** Moins de lettres que cela : un PDF scanné, ou sans texte. */
    private const int MIN_LETTERS = 20;

    /** La sortie de pdftotext, en octets, au plus : au-delà, elle s'arrête à la source. */
    private const int MAX_OUTPUT = 200_000;

    /** La mémoire du processus, en kilo-octets. */
    private const int MEMORY_KB = 600_000;

    /** Ce que pdftotext rend quand il manque. */
    private const int MISSING = 127;

    /**
     * @param int $pages   les pages d'un PDF lues au plus
     * @param int $length  les caractères gardés au plus
     * @param int $seconds le plus long qu'une lecture dure
     */
    public function __construct(
        private int $pages = self::PAGES,
        private int $length = self::LENGTH,
        private int $seconds = self::SECONDS,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function of(string $bytes, string $format): ?string
    {
        $format = strtolower(trim(explode(';', $format)[0]));

        if (str_starts_with($format, 'text/')) {
            return $this->tidy(mb_check_encoding($bytes, 'UTF-8') ? $bytes : (string) mb_convert_encoding($bytes, 'UTF-8', 'Windows-1252'));
        }

        if ('application/pdf' !== $format || !str_contains(substr($bytes, 0, 1024), '%PDF-')) {
            return null;
        }

        if (!class_exists(Process::class)) {
            $this->logger?->warning('symfony/process manque : le texte des PDF ne se tire pas.');

            return null;
        }

        $process = new Process(['sh', '-c', $this->command()], env: []);
        $process->setInput($bytes);
        $process->setTimeout($this->seconds);

        try {
            $process->run();
        } catch (\Throwable $failure) {
            $this->logger?->info('Un PDF ne s\'est pas lu : {reason}', ['reason' => $failure->getMessage()]);

            return null;
        }

        if (!$process->isSuccessful()) {
            if (self::MISSING === $process->getExitCode()) {
                $this->logger?->warning('pdftotext manque : le texte des PDF ne se tire pas.');
            }

            return null;
        }

        return $this->tidy($process->getOutput());
    }

    /**
     * La commande lancée : un environnement vide, « nobody » quand on est root, la mémoire et le
     * temps de calcul bornés (pdftotext s'arrête même si le processus qui l'attend est mort), et la sortie coupée à la source (couper le tube arrête pdftotext).
     */
    public function command(): string
    {
        $run = 'ulimit -v '.self::MEMORY_KB.' && ulimit -t '.max(1, $this->seconds).' && pdftotext -q -enc UTF-8 -nopgbrk -l '.$this->pages.' - - | head -c '.self::MAX_OUTPUT;
        $drop = 'setpriv --reuid=65534 --regid=65534 --clear-groups --no-new-privs';

        return 'command -v pdftotext >/dev/null || exit '.self::MISSING.'; '
            .'if [ "$(id -u)" = 0 ]; then exec env -i PATH=/usr/bin:/bin '.$drop.' sh -c '.escapeshellarg($run).'; '
            .'else exec env -i PATH=/usr/bin:/bin sh -c '.escapeshellarg($run).'; fi';
    }

    private function tidy(string $text): ?string
    {
        if (!mb_check_encoding($text, 'UTF-8')) {
            $text = (string) mb_convert_encoding($text, 'UTF-8', 'UTF-8');
        }

        $text = str_replace(["\r\n", "\r", "\f"], "\n", $text);
        $text = (string) preg_replace('/[^\P{Cc}\n\t]+/u', '', $text);
        $text = (string) preg_replace('/[ \t\x{00A0}]+/u', ' ', $text);
        $text = (string) preg_replace('/ *\n */', "\n", $text);
        $text = trim((string) preg_replace("/\n{3,}/", "\n\n", $text));

        if (preg_match_all('/\p{L}/u', $text) < self::MIN_LETTERS) {
            return null;
        }

        return mb_strlen($text) > $this->length ? mb_substr($text, 0, $this->length).' …' : $text;
    }
}
