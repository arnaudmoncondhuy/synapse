<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Ovh;

use Symfony\AI\Platform\Contract\Normalizer\ToolNormalizer;
use Symfony\AI\Platform\Tool\Tool;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * Un outil tel qu'OVH l'accepte : toujours avec un champ `parameters`, même quand il n'attend rien.
 * Sans ce champ, OVH refuse l'appel entier (HTTP 422).
 */
final readonly class OvhToolNormalizer implements NormalizerInterface
{
    public function __construct(private ToolNormalizer $tools = new ToolNormalizer())
    {
    }

    public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
    {
        return $data instanceof Tool;
    }

    public function getSupportedTypes(?string $format): array
    {
        return [Tool::class => true];
    }

    /**
     * @return array<string, mixed>
     */
    public function normalize(mixed $data, ?string $format = null, array $context = []): array
    {
        \assert($data instanceof Tool);
        $tool = $this->tools->normalize($data, $format, $context);

        return ['function' => $tool['function'] + ['parameters' => ['type' => 'object', 'properties' => new \stdClass()]]] + $tool;
    }
}
