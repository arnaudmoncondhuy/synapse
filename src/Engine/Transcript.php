<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Engine;

use ArnaudMoncondhuy\Synapse\Entry;
use ArnaudMoncondhuy\Synapse\EntryKind;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\Content\Text;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\MessageInterface;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Serializer\MessageNormalizer;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;

/**
 * Le passage entre les lignes du fil et les messages que lit le modèle.
 *
 * C'est le seul endroit qui connaît la forme enregistrée d'un message : celle du normaliseur de
 * Symfony AI, qui garde la réflexion du modèle et ses signatures.
 */
final readonly class Transcript
{
    private MessageNormalizer $normalizer;

    public function __construct()
    {
        $this->normalizer = new MessageNormalizer();
    }

    /**
     * @return array<string, mixed>
     */
    public function record(MessageInterface $message): array
    {
        return $this->normalizer->normalize($message, null, [AbstractNormalizer::IGNORED_ATTRIBUTES => ['metadata']]);
    }

    private const array WEEKDAYS = ['dimanche', 'lundi', 'mardi', 'mercredi', 'jeudi', 'vendredi', 'samedi'];

    private const array MONTHS = ['janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];

    /**
     * Ce que le modèle reçoit : la consigne, le résumé du début du fil s'il y en a un, puis les
     * messages qui le suivent, dans leur ordre.
     *
     * Rien ne dépend de l'heure de l'appel : le même fil rend les mêmes messages, et le
     * fournisseur peut garder leur début en cache. Chaque demande porte l'heure où elle a été
     * posée, lue dans sa ligne.
     *
     * @param list<Entry> $entries
     */
    public function messages(array $entries, string $instructions): MessageBag
    {
        $messages = [Message::forSystem($instructions)];
        $summary = $this->lastSummary($entries);

        if (null !== $summary) {
            $messages[] = Message::ofUser("Voici le résumé du début de ce fil, devenu trop long pour être relu en entier :\n\n".self::text($summary->payload['text'] ?? null));
        }

        foreach ($this->live($entries) as $entry) {
            if (!$entry->kind->isMessage()) {
                continue;
            }

            $message = $this->read($entry);
            $messages[] = $message instanceof UserMessage
                ? new UserMessage(new Text(self::preamble($entry)), ...$message->getContent())
                : $message;
        }

        return new MessageBag(...$messages);
    }

    /**
     * Le dernier résumé du fil, s'il y en a un.
     *
     * @param list<Entry> $entries
     */
    public function lastSummary(array $entries): ?Entry
    {
        for ($i = \count($entries) - 1; $i >= 0; --$i) {
            if (EntryKind::Summary === $entries[$i]->kind) {
                return $entries[$i];
            }
        }

        return null;
    }

    /**
     * Les lignes que le dernier résumé ne couvre pas : celles que le modèle relit encore.
     *
     * @param list<Entry> $entries
     *
     * @return list<Entry>
     */
    public function live(array $entries): array
    {
        $summary = $this->lastSummary($entries);
        $covered = null === $summary || !\is_int($summary->payload['covers'] ?? null) ? 0 : $summary->payload['covers'];

        return array_values(array_filter($entries, static fn (Entry $entry): bool => $entry->sequence > $covered && EntryKind::Summary !== $entry->kind));
    }

    /**
     * Le nombre de tokens que le dernier appel au modèle a envoyés, s'il a eu lieu depuis le
     * dernier résumé : la taille de ce que le modèle relit.
     *
     * @param list<Entry> $entries
     */
    public function lastPromptSize(array $entries): int
    {
        for ($i = \count($entries) - 1; $i >= 0; --$i) {
            if (EntryKind::Summary === $entries[$i]->kind) {
                return 0;
            }

            if (EntryKind::AssistantMessage === $entries[$i]->kind) {
                $usage = $entries[$i]->payload['usage'] ?? null;

                return \is_array($usage) && \is_int($usage['input'] ?? null) ? $usage['input'] : 0;
            }
        }

        return 0;
    }

    /**
     * Le rang jusqu'où résumer le fil pour n'en garder, mot pour mot, que la fin.
     *
     * La coupe tombe de préférence juste avant une demande : la fin gardée est alors faite
     * d'échanges entiers, autant qu'il en tient dans la taille dite. Quand le dernier échange
     * est à lui seul trop long, elle tombe juste avant une réponse du modèle, jamais entre un
     * appel d'outil et son résultat, et garde au moins la dernière réponse avec ses outils.
     *
     * @param list<Entry> $entries
     * @param int         $keptSize la taille de la fin à garder, en caractères de ses lignes
     *
     * @return ?int le rang de la dernière ligne à résumer, ou rien quand il n'y a rien à résumer
     */
    public function cut(array $entries, int $keptSize): ?int
    {
        $live = $this->live($entries);
        $betweenExchanges = null;
        $withinExchange = null;
        $size = 0;

        for ($i = \count($live) - 1; $i > 0; --$i) {
            $size += \strlen(json_encode($live[$i]->payload, \JSON_UNESCAPED_UNICODE) ?: '');
            $fits = $size <= $keptSize;

            if (EntryKind::UserMessage === $live[$i]->kind && $fits) {
                $betweenExchanges = $live[$i - 1]->sequence;
            }

            if ((EntryKind::UserMessage === $live[$i]->kind || EntryKind::AssistantMessage === $live[$i]->kind) && ($fits || null === $withinExchange)) {
                $withinExchange = $live[$i - 1]->sequence;
            }

            if (!$fits && null !== $withinExchange) {
                break;
            }
        }

        return $betweenExchanges ?? $withinExchange;
    }

    /**
     * Le récit, en texte, des lignes à résumer : ce qu'un modèle lit pour en écrire le résumé.
     *
     * @param list<Entry> $entries
     * @param int         $until      le rang de la dernière ligne à raconter
     * @param int         $resultSize la taille au-delà de laquelle un résultat d'outil est coupé
     */
    public function narrate(array $entries, int $until, int $resultSize = 1500): string
    {
        $lines = [];
        $summary = $this->lastSummary($entries);

        if (null !== $summary) {
            $lines[] = "Résumé déjà écrit du tout début :\n".self::text($summary->payload['text'] ?? null);
        }

        foreach ($this->live($entries) as $entry) {
            if ($entry->sequence > $until || !$entry->kind->isMessage()) {
                continue;
            }

            $content = self::text($entry->payload['message']['content'] ?? null);

            if (EntryKind::UserMessage === $entry->kind) {
                $lines[] = \sprintf('Demande %s : %s', self::preamble($entry), $content);
            } elseif (EntryKind::ToolResult === $entry->kind) {
                $lines[] = 'Résultat de l\'outil : '.(mb_strlen($content) > $resultSize ? mb_substr($content, 0, $resultSize).' […]' : $content);
            } else {
                $message = $this->read($entry);
                \assert($message instanceof AssistantMessage);

                if ('' !== $content) {
                    $lines[] = 'Agent : '.$content;
                }

                foreach ($message->getToolCalls() as $call) {
                    $lines[] = \sprintf('L\'agent appelle l\'outil %s avec %s', $call->getName(), json_encode($call->getArguments(), \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES) ?: '{}');
                }
            }
        }

        return implode("\n\n", $lines);
    }

    /**
     * La dernière demande posée sur le fil, mot pour mot, quand elle fait partie de ce qui est résumé.
     *
     * @param list<Entry> $entries
     * @param int         $until   le rang de la dernière ligne résumée
     */
    public function requestWithin(array $entries, int $until): ?string
    {
        $request = null;

        foreach ($entries as $entry) {
            if (EntryKind::UserMessage === $entry->kind) {
                $request = $entry->sequence <= $until ? self::text($entry->payload['message']['content'] ?? null) : null;
                $context = self::context($entry);

                if (null !== $request && '' !== $context) {
                    $request .= " »\n\nAvec elle, tu avais reçu ceci :\n".$context."\n« fin de ce que tu avais reçu";
                }
            }
        }

        return $request;
    }

    /**
     * L'appel d'outil que le modèle attend encore, et s'il était déjà parti.
     *
     * Les appels d'une réponse s'exécutent dans leur ordre, un à la fois : il suffit donc de
     * compter, après cette réponse, les outils partis et les résultats rendus. Aucun identifiant
     * n'est nécessaire, et certains modèles n'en donnent pas.
     *
     * @param list<Entry> $entries
     *
     * @return array{call: ToolCall, started: bool, request: ?Entry}|null avec la ligne qui demande un
     *                                                                    accord pour cet appel, tant que
     *                                                                    la décision n'est pas rendue
     */
    public function nextToolCall(array $entries): ?array
    {
        $calls = [];
        $started = 0;
        $answered = 0;
        $request = null;

        foreach ($entries as $entry) {
            if (EntryKind::AssistantMessage === $entry->kind) {
                $message = $this->read($entry);
                \assert($message instanceof AssistantMessage);
                $calls = array_values($message->getToolCalls());
                $started = 0;
                $answered = 0;
                $request = null;
            } elseif (EntryKind::ToolStarted === $entry->kind) {
                ++$started;
            } elseif (EntryKind::ToolResult === $entry->kind) {
                ++$answered;
                $request = null;
            } elseif (EntryKind::ApprovalRequested === $entry->kind) {
                $request = $entry;
            } elseif (EntryKind::ApprovalDecided === $entry->kind) {
                $request = null;
            } elseif (EntryKind::UserMessage === $entry->kind) {
                $calls = [];
            }
        }

        if (!isset($calls[$answered])) {
            return null;
        }

        return ['call' => $calls[$answered], 'started' => $started > $answered, 'request' => $request];
    }

    /**
     * Vrai quand le fil se termine par une réponse du modèle écrite par ce travail.
     *
     * @param list<Entry> $entries
     */
    public function endsWithAnswerOf(array $entries, string $runId): bool
    {
        for ($i = \count($entries) - 1; $i >= 0; --$i) {
            if ($entries[$i]->kind->isMessage()) {
                return EntryKind::AssistantMessage === $entries[$i]->kind && $entries[$i]->runId === $runId;
            }
        }

        return false;
    }

    /**
     * Vrai quand le dernier message du fil est une réponse du modèle : il n'y a rien à poursuivre.
     *
     * @param list<Entry> $entries
     */
    public function endsWithAnswer(array $entries): bool
    {
        for ($i = \count($entries) - 1; $i >= 0; --$i) {
            if ($entries[$i]->kind->isMessage()) {
                return EntryKind::AssistantMessage === $entries[$i]->kind;
            }
        }

        return false;
    }

    /**
     * Ce qui précède une demande dans ce que lit le modèle : son heure, puis ce que l'agent a
     * reçu d'office avec elle.
     */
    private static function preamble(Entry $entry): string
    {
        $context = self::context($entry);

        return self::stamp($entry->createdAt).('' === $context ? '' : "\n".$context."\n\nLa demande :");
    }

    /**
     * Le contexte du sujet et le sommaire des notes enregistrés avec une demande.
     */
    private static function context(Entry $entry): string
    {
        $parts = [];

        if (\is_string($entry->payload['briefing'] ?? null)) {
            $parts[] = "Ce que l'application sait du sujet :\n".$entry->payload['briefing'];
        }

        if (\is_array($entry->payload['notes'] ?? null)) {
            $lines = [];
            foreach ($entry->payload['notes'] as $note) {
                if (\is_array($note) && \is_string($note['name'] ?? null) && \is_string($note['summary'] ?? null)) {
                    $lines[] = \sprintf('- %s : %s', $note['name'], $note['summary']);
                }
            }

            $parts[] = [] === $lines ? "Tu n'as encore aucune note." : "Le sommaire de tes notes :\n".implode("\n", $lines);
        }

        return implode("\n\n", $parts);
    }

    /**
     * L'heure d'une demande, telle que le modèle la lit.
     */
    private static function stamp(\DateTimeImmutable $at): string
    {
        return \sprintf('[%s %d %s %d, %s]', self::WEEKDAYS[(int) $at->format('w')], (int) $at->format('j'), self::MONTHS[(int) $at->format('n') - 1], (int) $at->format('Y'), $at->format('H:i'));
    }

    private static function text(mixed $value): string
    {
        return \is_string($value) ? $value : '';
    }

    private function read(Entry $entry): MessageInterface
    {
        return $this->normalizer->denormalize($entry->payload['message'], MessageInterface::class);
    }
}
