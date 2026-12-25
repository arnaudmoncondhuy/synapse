<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tool;

use ArnaudMoncondhuy\Synapse\Agent\Labeled;
use ArnaudMoncondhuy\Synapse\Agent\LeavesNoTrace;
use ArnaudMoncondhuy\Synapse\Agent\RunScope;
use ArnaudMoncondhuy\Synapse\Brief;
use ArnaudMoncondhuy\Synapse\CallContext;
use ArnaudMoncondhuy\Synapse\Capability;
use ArnaudMoncondhuy\Synapse\Gateway\Gateway;
use ArnaudMoncondhuy\Synapse\ImageStore;
use ArnaudMoncondhuy\Synapse\KeptImage;
use ArnaudMoncondhuy\Synapse\Purpose;
use ArnaudMoncondhuy\Synapse\ToolPermission;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Result\BinaryResult;
use Symfony\AI\Platform\Result\MultiPartResult;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Tool\ToolEffectHints;

/**
 * Dessine une image par la porte unique, avec l'usage que l'application réserve aux images, et la
 * range là où l'application les montre.
 */
#[ToolPermission(ToolPermission::ANYONE)]
#[AsTool(KeptImage::TOOL, 'Crée une image (illustration, schéma, dessin, scène, photo réaliste) et la montre à la personne. À appeler quand elle demande de dessiner, illustrer ou montrer quelque chose en image. `prompt` : une description visuelle précise (sujet, décor, style, couleurs, cadrage). N\'y mets jamais le nom d\'une personne ni une information personnelle : seulement ce qui se voit. Une image par appel.', effectHints: new ToolEffectHints(readOnlyHint: false, destructiveHint: false, openWorldHint: true))]
final readonly class GenerateImageTool implements LeavesNoTrace, Labeled
{
    public static function label(): string
    {
        return 'Dessiner une image';
    }

    public function __construct(
        private Gateway $gateway,
        private Purpose $purpose,
        private ImageStore $images,
        private RunScope $scope,
        private LoggerInterface $logger = new NullLogger(),
        private Brief $brief = new Brief(),
    ) {
    }

    /**
     * @param string $prompt la description visuelle de l'image
     */
    public function __invoke(string $prompt): string
    {
        try {
            $result = $this->gateway->ask(
                $this->purpose,
                new MessageBag(Message::ofUser($this->brief->own('La demande d\'image', $prompt))),
                [],
                ($this->scope->context() ?? new CallContext())->forOwnRole(),
                [Capability::ImageOutput],
            );
        } catch (\Throwable $failure) {
            $this->logger->warning('La création d\'une image a échoué : {error}.', ['error' => $failure::class]);

            return 'La création de l\'image a échoué ou a été refusée. Dis-le simplement à la personne.';
        }

        $image = self::imageOf($result);

        if (null === $image) {
            return 'Le modèle n\'a pas rendu d\'image. Dis-le simplement à la personne.';
        }

        $reference = $this->images->keep($image->getContent(), $image->getMimeType() ?? 'image/png', $prompt);

        return KeptImage::told($reference);
    }

    private static function imageOf(ResultInterface $result): ?BinaryResult
    {
        if ($result instanceof BinaryResult) {
            return $result;
        }

        if ($result instanceof MultiPartResult) {
            foreach ($result->getContent() as $part) {
                if ($part instanceof BinaryResult) {
                    return $part;
                }
            }
        }

        return null;
    }
}
