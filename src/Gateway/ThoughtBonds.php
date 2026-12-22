<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Gateway;

use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\Content\ContentInterface;
use Symfony\AI\Platform\Message\Content\File;
use Symfony\AI\Platform\Message\Content\Text;
use Symfony\AI\Platform\Message\Content\Thinking;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\MessageInterface;
use Symfony\AI\Platform\Message\SystemMessage;
use Symfony\AI\Platform\Message\ToolCallMessage;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Tool\Tool;

/**
 * Ce que chaque réflexion de Claude suivait quand elle a été écrite.
 *
 * Claude signe une réflexion avec tout ce qui la précède — la consigne, les outils, chaque message —
 * et refuse la demande qui la lui rend derrière autre chose. Une réflexion ne repart donc que
 * derrière exactement ce qu'elle suivait. Une réflexion dont on ne sait pas ce qu'elle suivait,
 * parce qu'un autre processus l'a reçue, ne repart pas non plus : le modèle continue sans elle,
 * alors qu'une demande refusée ne répond rien.
 *
 * @internal
 */
final class ThoughtBonds
{
    /** Combien de réflexions se retiennent ; les plus vieilles s'oublient d'abord. */
    private const int KEPT = 1000;

    /** @var array<string, string> par l'empreinte de la signature, celle de ce qui précédait */
    private array $before = [];

    /**
     * L'entrée sans les réflexions que Claude refuserait, et l'empreinte de tout ce qui part, que
     * {@see self::learn()} attend avec la réponse.
     *
     * @param array<string, mixed> $options les réglages entiers de l'appel
     *
     * @return array{MessageBag, string}
     */
    public function untie(MessageBag $messages, array $options): array
    {
        $print = hash('sha256', serialize([
            $messages->getSystemMessage()?->getContent(),
            array_map(
                static fn (mixed $tool): mixed => $tool instanceof Tool ? [$tool->getName(), $tool->getDescription(), $tool->getParameters()] : $tool,
                \is_array($options['tools'] ?? null) ? array_values($options['tools']) : [],
            ),
            $options['server_tools'] ?? null,
        ]));
        $kept = [];
        $changed = false;

        foreach ($messages->getMessages() as $message) {
            if ($message instanceof SystemMessage) {
                $kept[] = $message;

                continue;
            }

            if (!$message instanceof AssistantMessage) {
                $print = self::after($print, $message);
                $kept[] = $message;

                continue;
            }

            $parts = [];
            $next = self::opened($print);

            foreach ($message->getContent() as $part) {
                if ($part instanceof Thinking) {
                    if ($next === ($this->before[self::key($part)] ?? null)) {
                        $parts[] = $part;
                    }

                    continue;
                }

                $next = self::with($next, $part);
                $parts[] = $part;
            }

            if ($parts === $message->getContent()) {
                $kept[] = $message;
                $print = $next;

                continue;
            }

            $changed = true;

            // Un message qui ne portait que des réflexions partirait vide.
            if ([] !== $parts) {
                $kept[] = new AssistantMessage(...$parts);
                $print = $next;
            }
        }

        return [$changed ? new MessageBag(...$kept)->withId($messages->getId()) : $messages, $print];
    }

    /**
     * Retient ce que suivait chaque réflexion de cette réponse, donnée à l'appel de cette empreinte.
     */
    public function learn(string $print, AssistantMessage $answer): void
    {
        $print = self::opened($print);

        foreach ($answer->getContent() as $part) {
            if ($part instanceof Thinking) {
                if (null !== $part->getSignature()) {
                    $this->before[self::key($part)] = $print;
                }
            } else {
                $print = self::with($print, $part);
            }
        }

        $this->before = \array_slice($this->before, -self::KEPT, null, true);
    }

    private static function key(Thinking $thinking): string
    {
        return hash('sha256', $thinking->getSignature() ?? '');
    }

    private static function opened(string $print): string
    {
        return hash('sha256', $print."\0assistant");
    }

    private static function after(string $print, MessageInterface $message): string
    {
        $print = hash('sha256', $print."\0".$message->getRole()->value.($message instanceof ToolCallMessage ? "\0".$message->getToolCall()->getId() : ''));

        foreach ((array) $message->getContent() as $part) {
            $print = self::with($print, $part);
        }

        return $print;
    }

    private static function with(string $print, mixed $part): string
    {
        return hash('sha256', $print."\0".match (true) {
            \is_string($part) => 'text'.$part,
            $part instanceof Text => 'text'.$part->getText(),
            $part instanceof ToolCall => 'call'.serialize([$part->getId(), $part->getName(), $part->getArguments()]),
            $part instanceof File => $part::class.$part->getFormat().hash('sha256', $part->asBinary()),
            $part instanceof ContentInterface => $part::class.serialize($part),
            default => get_debug_type($part),
        });
    }
}
