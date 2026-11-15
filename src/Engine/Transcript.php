<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Engine;

use ArnaudMoncondhuy\Synapse\Entry;
use ArnaudMoncondhuy\Synapse\EntryKind;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\MessageInterface;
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

    /**
     * Ce que le modèle reçoit : la consigne, puis les messages du fil dans leur ordre.
     *
     * @param list<Entry> $entries
     */
    public function messages(array $entries, string $instructions): MessageBag
    {
        $messages = [Message::forSystem($instructions)];

        foreach ($entries as $entry) {
            if ($entry->kind->isMessage()) {
                $messages[] = $this->read($entry);
            }
        }

        return new MessageBag(...$messages);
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

    private function read(Entry $entry): MessageInterface
    {
        return $this->normalizer->denormalize($entry->payload['message'], MessageInterface::class);
    }
}
