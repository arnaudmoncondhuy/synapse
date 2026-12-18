<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Gateway;

use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Ce qu'un appel en cours a donné à tracer, en attendant qu'il s'écrive au journal.
 *
 * @internal
 */
final class TraceDraft
{
    /** @var array<mixed>|string|object|null */
    public array|string|object|null $input = null;

    /** @var array<string, mixed> */
    public array $options = [];

    public ?ResultInterface $result = null;

    /** Le texte d'une réponse en flux, morceau après morceau. */
    public string $streamed = '';

    /** @var list<ToolCall> les outils qu'une réponse en flux demande */
    public array $streamedToolCalls = [];

    /** Le corps de la demande, tel qu'il est parti sur le fil. */
    public ?string $request = null;

    /** La réponse du fournisseur, lue une fois l'appel terminé. */
    public ?ResponseInterface $response = null;
}
