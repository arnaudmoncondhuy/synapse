<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Gateway;

use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Ce qu'un appel en cours a donné à tracer, en attendant qu'il s'écrive au journal. Les outils
 * offerts et ceux que la réponse demande se relèvent toujours : le journal en garde les noms.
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

    /** @var list<string> les outils offerts à l'appel, par leur nom */
    public array $offered = [];

    /** @var list<ToolCall> les outils qu'une réponse en flux demande */
    public array $streamedToolCalls = [];

    /** Le corps de la demande, tel qu'il est parti sur le fil. */
    public ?string $request = null;

    /** La réponse du fournisseur, lue une fois l'appel terminé. */
    public ?ResponseInterface $response = null;

    /** Combien de secondes le fournisseur demande d'attendre, quand son quota est atteint et qu'il le dit. */
    public ?float $askedWait = null;
}
