<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Gateway;

use ArnaudMoncondhuy\Synapse\Brief;
use ArnaudMoncondhuy\Synapse\BriefPiece;
use ArnaudMoncondhuy\Synapse\BriefReading;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\Content\Text;
use Symfony\AI\Platform\Message\Content\Thinking;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\SystemMessage;
use Symfony\AI\Platform\Message\Template;
use Symfony\AI\Platform\Message\ToolCallMessage;
use Symfony\AI\Platform\Result\ToolCall;

/**
 * Lit ce qu'un appel donne au modèle, morceau par morceau. Les consignes et les messages de
 * l'application se cherchent dans les morceaux qu'elle a nommés ({@see Brief}) ; le reste se nomme
 * seul : ce qu'un outil a rendu ({@see TOOL} suivi de son nom), ce que le modèle a déjà répondu
 * ({@see ANSWERS}) et les fichiers joints ({@see FILES}, comptés sans taille). Ces noms se lisent
 * à l'écran tels quels, sans leur début.
 */
final readonly class BriefReader
{
    public const string TOOL = Brief::OWN.'Ce qu\'a rendu ';
    public const string ANSWERS = Brief::OWN.'Ses réponses d\'avant';
    public const string FILES = Brief::OWN.'Fichiers joints';

    public function __construct(private Brief $brief)
    {
    }

    /**
     * @param array<mixed>|string|object $input
     *
     * @return ?BriefReading nul pour ce qui n'est ni un texte ni une suite de messages
     */
    public function read(array|string|object $input): ?BriefReading
    {
        if (\is_string($input)) {
            return $this->brief->readIn([$input]);
        }

        if (!$input instanceof MessageBag) {
            return null;
        }

        $texts = [];
        $named = [];

        foreach ($input->getMessages() as $message) {
            if ($message instanceof SystemMessage) {
                $content = $message->getContent();
                $texts[] = $content instanceof Template ? $content->getTemplate() : $content;

                continue;
            }

            if ($message instanceof ToolCallMessage) {
                $named[] = new BriefPiece(self::toolPiece($message->getToolCall()), mb_strlen($message->asText() ?? ''));

                continue;
            }

            if ($message instanceof AssistantMessage) {
                $named[] = new BriefPiece(self::ANSWERS, self::answerSigns($message), 1);

                continue;
            }

            $content = $message->getContent();

            foreach (\is_array($content) ? $content : [] as $part) {
                if ($part instanceof Text) {
                    $texts[] = $part->getText();
                } else {
                    $named[] = new BriefPiece(self::FILES, 0, 1);
                }
            }
        }

        return $this->brief->readIn($texts)->with(...$named);
    }

    private static function toolPiece(ToolCall $call): string
    {
        return mb_substr(self::TOOL.$call->getName(), 0, Brief::NAME_LENGTH);
    }

    private static function answerSigns(AssistantMessage $message): int
    {
        $signs = 0;

        foreach ($message->getContent() as $part) {
            $signs += match (true) {
                $part instanceof Text => mb_strlen($part->getText()),
                $part instanceof Thinking => mb_strlen($part->getContent()),
                $part instanceof ToolCall => mb_strlen($part->getName().json_encode($part->getArguments(), \JSON_UNESCAPED_UNICODE)),
                default => 0,
            };
        }

        return $signs;
    }
}
