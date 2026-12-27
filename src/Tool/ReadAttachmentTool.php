<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tool;

use ArnaudMoncondhuy\Synapse\Agent\Labeled;
use ArnaudMoncondhuy\Synapse\Agent\OutsideText;
use ArnaudMoncondhuy\Synapse\Agent\ReadText;
use ArnaudMoncondhuy\Synapse\Agent\RunScope;
use ArnaudMoncondhuy\Synapse\Agent\ToolFiles;
use ArnaudMoncondhuy\Synapse\ConversationAttachment;
use ArnaudMoncondhuy\Synapse\Conversations;
use ArnaudMoncondhuy\Synapse\Fence;
use ArnaudMoncondhuy\Synapse\MessageRole;
use ArnaudMoncondhuy\Synapse\ReferencedFiles;
use ArnaudMoncondhuy\Synapse\ToolPermission;
use ArnaudMoncondhuy\Synapse\ToolStep;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;
use Symfony\AI\Platform\Message\Content\Document;
use Symfony\AI\Platform\Message\Content\File;
use Symfony\AI\Platform\Message\Content\Image;
use Symfony\AI\Platform\Tool\ToolEffectHints;

/**
 * Remet sous les yeux du modèle une pièce jointe de la conversation en cours, que le début du fil,
 * résumé ou oublié, ne lui montre plus. Il ne cherche que dans ce fil-là. Une pièce jointe que
 * l'application a déjà lue lui revient par son texte, sans que le fichier soit relu.
 */
#[ToolPermission(ToolPermission::ANYONE)]
#[AsTool('read_attachment', 'Relit une pièce jointe que la personne a envoyée plus tôt dans cette conversation et que tu ne vois plus. Donne son nom exact, tel que la conversation le cite. Ne t\'en sers que si la question en a besoin.', effectHints: new ToolEffectHints(readOnlyHint: true, openWorldHint: false))]
#[ToolStep('Je relis une pièce jointe')]
final readonly class ReadAttachmentTool implements Labeled
{
    public static function label(): string
    {
        return 'Lire une pièce jointe';
    }

    public const string NO_CONVERSATION = 'Cette réponse ne fait partie d\'aucune conversation : il n\'y a pas de pièce jointe à relire.';

    public const string NONE = 'Cette conversation n\'a aucune pièce jointe.';

    public function __construct(
        private Conversations $conversations,
        private RunScope $scope,
        private ?ReferencedFiles $referenced = null,
    ) {
    }

    /**
     * @param string $name le nom du fichier, par exemple « devis.pdf »
     */
    public function __invoke(string $name): ToolFiles|OutsideText|string
    {
        $conversation = $this->scope->context()?->conversation;

        if (null === $conversation) {
            return self::NO_CONVERSATION;
        }

        $name = Fence::name($name);
        $found = null;
        $names = [];

        $cited = null;

        foreach ($this->conversations->messages($conversation, 0, false) as $message) {
            foreach (MessageRole::User === $message->role ? $message->files() : [] as $place => $part) {
                $named = Fence::name(\is_string($part['name'] ?? null) ? $part['name'] : '');
                $names[] = $named;

                if ($named === $name) {
                    $found = [$message->id, $place, ReadText::of($part), \is_string($part['type'] ?? null) ? $part['type'] : 'file'];
                }
            }

            foreach ($message->references() as $part) {
                $names[] = $named = Fence::name($part['name']);

                if ($named === $name) {
                    $cited = $part;
                }
            }
        }

        if ([] === $names) {
            return self::NONE;
        }

        if (null !== $cited) {
            return $this->cited($cited['reference'], $name);
        }

        if (null !== $found && null !== $found[2]) {
            return ReadText::told($found[3], $name, $found[2]);
        }

        $attachment = null === $found ? null : $this->conversations->attachment($conversation, $found[0], $found[1]);

        if (null === $attachment) {
            return \sprintf('Aucune pièce jointe de cette conversation ne s\'appelle « %s ». Celles qu\'elle contient : %s.', $name, implode(', ', array_map(static fn (string $known): string => '« '.$known.' »', array_values(array_unique($names)))));
        }

        return new ToolFiles(\sprintf('Voici la pièce jointe « %s ».', Fence::name($attachment->name)), [self::content($attachment)]);
    }

    private function cited(string $reference, string $name): ToolFiles|OutsideText|string
    {
        $file = $this->referenced?->open($reference, $this->scope->context()?->account);

        if (null === $file) {
            return \sprintf('Le fichier « %s » n\'est plus accessible : il a été retiré, ou la personne n\'a plus le droit de le lire.', $name);
        }

        if (str_starts_with($file->format, 'text/')) {
            return new OutsideText($file->bytes, \sprintf('Voici le fichier « %s ».', Fence::name($file->name)), contacts: true);
        }

        return new ToolFiles(\sprintf('Voici le fichier « %s ».', Fence::name($file->name)), [self::content(new ConversationAttachment('', '', 0, $file->name, $file->format, $file->bytes))]);
    }

    private static function content(ConversationAttachment $attachment): File
    {
        $name = '' === $attachment->name ? null : $attachment->name;

        return match (true) {
            $attachment->image() => new Image($attachment->bytes, $attachment->format, $name),
            'application/pdf' === $attachment->format => new Document($attachment->bytes, $attachment->format, $name),
            default => new File($attachment->bytes, $attachment->format, $name),
        };
    }
}
