<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Demo;

use ArnaudMoncondhuy\Synapse\Gateway\Gateway;
use Symfony\AI\Platform\ModelCatalog\FallbackModelCatalog;
use Symfony\AI\Platform\ModelRouter\CatalogBasedModelRouter;
use Symfony\AI\Platform\Platform;
use Symfony\AI\Platform\Provider;
use Symfony\AI\Platform\Result\BinaryResult;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
use Symfony\AI\Platform\Result\Stream\Delta\ToolCallComplete;
use Symfony\AI\Platform\Result\StreamResult;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallResult;
use Symfony\AI\Platform\Result\VectorResult;
use Symfony\AI\Platform\Test\MockModelClient;
use Symfony\AI\Platform\Test\MockResultConverter;
use Symfony\AI\Platform\TokenUsage\TokenUsage;
use Symfony\AI\Platform\Vector\Vector;

/**
 * Un faux modèle, qui répond mot à mot et sans rien coûter.
 *
 * Il rend aussi de fausses empreintes, faites des mots de chaque texte.
 *
 * Il suit un petit scénario : un message qui parle d'une réparation la lui fait lire, et un
 * message qui demande de la classer lui fait proposer le geste ; un message qui demande un calcul
 * lui fait écrire un programme, sur le tableau CSV joint quand il y en a un ; un message qui porte une
 * adresse web la lui fait lire, et il joue aussi l'assistant de lecture ; tout autre message reçoit une
 * réponse qui montre la mise en forme.
 */
final class DemoModel
{
    private const string SHOWCASE = <<<'MD'
        Voici ce que je peux mettre en forme :

        - une **liste** à puces, avec du *texte en italique* ;
        - du `code en ligne` et un [lien](https://symfony.com) ;
        - un tableau :

        | Réparation | État |
        | --- | --- |
        | R-2026-031 | Pièce attendue |
        | R-2026-032 | Réparé, à facturer |

        ```php
        echo 'Bonjour';
        ```

        Demandez-moi par exemple « Où en est la réparation R-2026-031 ? », ou « Classe la réparation R-2026-032 ».
        MD;

    /** Les recettes d'un trimestre : leur total, un graphique et un tableau. */
    private const string TAKINGS = <<<'PY'
        import matplotlib
        matplotlib.use("Agg")
        import matplotlib.pyplot as plt
        from openpyxl import Workbook

        recettes = {"octobre": 2310.50, "novembre": 1984.00, "décembre": 2745.80}
        total = sum(recettes.values())
        print(f"Total : {total:.2f} €")
        print(f"Moyenne : {total / len(recettes):.2f} € par mois")

        plt.figure(figsize=(6, 3.5))
        plt.bar(list(recettes), list(recettes.values()), color="#2f6f9f")
        plt.ylabel("Recette (€)")
        plt.title("Recettes du trimestre")
        plt.tight_layout()
        plt.savefig("recettes.png", dpi=130)

        classeur = Workbook()
        feuille = classeur.active
        feuille.append(["Mois", "Recette"])
        for mois, recette in recettes.items():
            feuille.append([mois, recette])
        classeur.save("recettes.xlsx")
        PY;

    /** Le tableau joint : ses colonnes de nombres, additionnées. */
    private const string TABLE = <<<'PY'
        import csv

        with open("%s", encoding="utf-8-sig", newline="") as fichier:
            debut = fichier.read(2000)
            fichier.seek(0)
            lignes = list(csv.DictReader(fichier, delimiter=";" if ";" in debut else ","))

        print(f"{len(lignes)} lignes")
        for colonne in lignes[0]:
            try:
                valeurs = [float(ligne[colonne].replace(",", ".")) for ligne in lignes]
            except ValueError:
                continue
            print(f"{colonne} : total {sum(valeurs):.2f}")
        PY;

    public static function create(): Platform
    {
        $client = new MockModelClient(static function ($model, $payload, array $options): ResultInterface {
            if (isset($options[Gateway::EMBEDDING_TASK])) {
                $texts = array_map(strval(...), \is_array($payload) ? array_values($payload) : [$payload]);
                $vectors = new VectorResult(array_map(static fn (string $text): Vector => new Vector(self::sense($text)), $texts));
                $vectors->getMetadata()->add('token_usage', new TokenUsage(promptTokens: intdiv(array_sum(array_map(mb_strlen(...), $texts)), 4) + 1));

                return $vectors;
            }

            $usage = new TokenUsage(promptTokens: 1200, completionTokens: 180);

            if (['TEXT', 'IMAGE'] === ($options['generationConfig']['responseModalities'] ?? null)) {
                $picture = new BinaryResult(self::picture(), 'image/png');
                $picture->getMetadata()->add('token_usage', new TokenUsage(promptTokens: 30, completionTokens: 1290));

                return $picture;
            }

            if (['AUDIO'] === ($options['generationConfig']['responseModalities'] ?? null)) {
                $sound = new BinaryResult(self::tone(), 'audio/L16;rate=24000');
                $sound->getMetadata()->add('token_usage', new TokenUsage(promptTokens: 40, completionTokens: 300));

                return $sound;
            }

            $text = self::answer(\is_array($payload) ? $payload : []);

            if (\is_string($text) && str_contains((string) json_encode($payload, \JSON_UNESCAPED_UNICODE), 'LUE À VOIX HAUTE')) {
                $text = '<voix>Voici ma réponse, lue à voix haute par la fausse voix de la démonstration.</voix>'.$text;
            }

            if (true !== ($options['stream'] ?? false)) {
                $result = $text instanceof ToolCall ? new ToolCallResult([$text]) : new TextResult($text);
                $result->getMetadata()->add('token_usage', $usage);

                return $result;
            }

            return new StreamResult((static function () use ($text, $usage): \Generator {
                usleep(700_000);

                if ($text instanceof ToolCall) {
                    yield new ToolCallComplete([$text]);
                } else {
                    foreach (preg_split('/(?<= )/', $text) ?: [] as $word) {
                        usleep(45_000);
                        yield new TextDelta($word);
                    }
                }

                yield $usage;
            })());
        });

        return new Platform(
            [new Provider('demo', [$client], [new MockResultConverter()], new FallbackModelCatalog())],
            new CatalogBasedModelRouter(),
        );
    }

    /**
     * Une fausse empreinte de 3 072 nombres : chaque mot de plus de trois lettres, sans accent et
     * réduit à ses cinq premières lettres, ajoute un à une case. Deux textes qui partagent des mots
     * se ressemblent donc, comme deux textes qui parlent de la même chose avec un vrai modèle.
     *
     * @return non-empty-list<float>
     */
    private static function sense(string $text): array
    {
        $vector = array_fill(0, 3072, 0.0);
        $plain = strtolower((string) iconv('UTF-8', 'ASCII//TRANSLIT', $text));

        foreach (preg_split('/[^a-z]+/', $plain, -1, \PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            if (\strlen($word) > 3) {
                ++$vector[crc32(substr($word, 0, 5)) % 3072];
            }
        }

        $length = sqrt(array_sum(array_map(static fn (float $value): float => $value * $value, $vector))) ?: 1.0;
        $sense = [];

        foreach ($vector as $value) {
            $sense[] = $value / $length;
        }

        return $sense;
    }

    /**
     * Deux notes brèves, en son brut de 16 bits : de quoi entendre que la lecture marche, sans
     * fournisseur.
     */
    /**
     * Un dégradé du bleu au orangé, dessiné point par point : la fausse image de la démonstration.
     */
    private static function picture(): string
    {
        [$width, $height] = [480, 300];
        $rows = '';

        for ($y = 0; $y < $height; ++$y) {
            $rows .= "\0";
            $mix = $y / ($height - 1);

            for ($x = 0; $x < $width; ++$x) {
                $rows .= \chr((int) (40 + 200 * $mix)).\chr((int) (70 + 80 * $mix)).\chr((int) (150 - 90 * $mix));
            }
        }

        $chunk = static fn (string $type, string $data): string => pack('N', \strlen($data)).$type.$data.pack('N', crc32($type.$data));

        return "\x89PNG\r\n\x1a\n".$chunk('IHDR', pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0)).$chunk('IDAT', (string) gzcompress($rows)).$chunk('IEND', '');
    }

    private static function tone(): string
    {
        $pcm = '';

        foreach ([523.25, 659.25] as $frequency) {
            for ($sample = 0; $sample < 7200; ++$sample) {
                $fade = min(1.0, $sample / 600, (7200 - $sample) / 600);
                $pcm .= pack('v', (int) (sin(2 * \M_PI * $frequency * $sample / 24000) * 9000 * $fade) & 0xFFFF);
            }
        }

        return $pcm;
    }

    private static function summary(string $reference): string
    {
        $repair = Workshop::repair($reference);

        return null === $repair
            ? \sprintf('Je ne trouve pas la réparation **%s**.', $reference)
            : \sprintf("La réparation **%s** concerne un %s chez %s (%s).\n\n- ouverte le %s ;\n- état : %s.\n\nDites-moi si je dois la classer.", $reference, mb_strtolower($repair['appareil']), $repair['client'], $repair['ville'], $repair['ouvert'], mb_strtolower($repair['etat']));
    }

    /**
     * Les lignes que le programme a affichées.
     *
     * @return list<string>
     */
    private static function displayed(string $after): array
    {
        $shown = 1 === preg_match('/Affiché :\\\\+n(.*?)(?:\\\\+n--- fin|\\\\+n\\\\+n|")/su', $after, $found) ? $found[1] : '';

        return array_values(array_filter(preg_split('/\\\\+n/', $shown) ?: []));
    }

    /**
     * La première phrase un peu longue de la page affichée.
     */
    private static function sentence(string $page): string
    {
        $text = (string) preg_replace('/⟦[^⟧]*⟧/u', '', (string) json_decode($page));

        foreach (explode("\n", substr($text, (int) strrpos($text, 'Adresse : '))) as $line) {
            if (1 === preg_match('/^.{80,}?\.(?= |$)/u', trim($line), $found)) {
                return (string) preg_replace('/\s+/u', ' ', $found[0]);
            }
        }

        return 'rien de lisible';
    }

    /**
     * @param array<mixed> $payload
     */
    private static function answer(array $payload): string|ToolCall
    {
        $said = '';
        $written = '';
        $since = [];

        foreach (\is_array($payload['messages'] ?? null) ? $payload['messages'] : [] as $message) {
            if (!\is_array($message)) {
                continue;
            }

            if ('user' === ($message['role'] ?? null)) {
                $written = (string) json_encode($message['content'] ?? '', \JSON_UNESCAPED_UNICODE);
                $said = mb_strtolower($written);
                $since = [];
            } else {
                $since[] = (string) json_encode($message, \JSON_UNESCAPED_UNICODE);
            }
        }

        $after = implode("\n", $since);
        preg_match('/r-\d{4}-\d{3}/', $said, $found);
        $reference = strtoupper($found[0] ?? 'R-2026-031');

        if (str_starts_with($written, '"Question : ')) {
            return '' === $after ? new ToolCall('call-'.bin2hex(random_bytes(4)), 'scroll', ['direction' => 'down']) : 'La page dit : « '.self::sentence($written).' »';
        }

        return match (true) {
            str_contains($after, 'Page lue : ') => 'J\'ai ouvert la page. '.(1 === preg_match('/La page dit : « .*? »/u', stripslashes($after), $read) ? $read[0] : 'Rien n\'y répond.'),
            str_contains($after, 'refuse les visites automatiques') => 'Ce site refuse les visites automatiques. Vous pouvez ouvrir la page vous-même, sous cette réponse.',
            str_contains($after, 'browse_web') => 'Je n\'ai pas pu ouvrir cette page : le navigateur ne répond pas, ou l\'adresse est introuvable.',
            1 === preg_match('~https?://[^\s"\\\\]+~', stripslashes($written), $page) => new ToolCall('call-'.bin2hex(random_bytes(4)), 'browse_web', ['address' => $page[0], 'question' => 'Que dit cette page ?']),
            str_contains($after, 'Affiché :') && str_contains($after, 'recettes.png') => 'Vos recettes du trimestre font **7 040,30 €**, soit 2 346,77 € par mois en moyenne. Le graphique et le tableau sont joints à cette réponse.',
            str_contains($after, 'Affiché :') => "Voici ce que donne votre tableau :\n\n- ".implode("\n- ", self::displayed($after)),
            str_contains($after, 'run_code') => 'Je n\'ai pas pu faire ce calcul : le bac à sable ne répond pas, ou le programme a échoué.',
            str_contains($said, 'calcul') || str_contains($said, 'résume') && str_contains($said, '.csv') => new ToolCall('call-'.bin2hex(random_bytes(4)), 'run_code', 1 === preg_match('/[\w.-]+\.csv/iu', $written, $table)
                ? ['code' => \sprintf(self::TABLE, $table[0]), 'files' => [$table[0]]]
                : ['code' => self::TAKINGS]),
            str_contains($after, 'Image créée') => 'Voici le dessin demandé : un ciel du soir au-dessus de l\'atelier.',
            str_contains($after, 'generate_image') => 'Le dessin n\'a pas pu se faire cette fois.',
            str_contains($said, 'dessine') => new ToolCall('call-'.bin2hex(random_bytes(4)), 'generate_image', ['prompt' => 'Un ciel du soir au-dessus d\'un atelier de réparation']),
            str_contains($after, 'classée') => \sprintf('C\'est fait : la réparation **%s** est classée. Elle n\'apparaîtra plus dans les réparations en cours.', $reference),
            str_contains($after, 'close_record') => \sprintf('Entendu, je laisse la réparation **%s** ouverte.', $reference),
            str_contains($said, 'class') || str_contains($said, 'ferme') => new ToolCall('call-'.bin2hex(random_bytes(4)), 'close_record', ['reference' => $reference]),
            str_contains($after, 'Client :') => self::summary($reference),
            str_contains($said, 'r-20') || str_contains($said, 'réparation') => new ToolCall('call-'.bin2hex(random_bytes(4)), 'look_up_record', ['reference' => $reference]),
            default => self::SHOWCASE,
        };
    }
}
