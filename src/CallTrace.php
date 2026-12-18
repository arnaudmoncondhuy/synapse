<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Ce qui est parti au modèle lors d'un appel, et ce qui en est revenu, pour relire un appel en
 * entier : la consigne, les messages, les outils proposés et demandés, la réponse, et l'échange
 * tel qu'il est passé sur le fil.
 *
 * Elle se range à part du journal, qui ne garde que des identifiants : elle contient le texte
 * des conversations, ne s'écrit que si l'application l'a permis, s'efface au bout de quelques
 * jours, et ses secrets y sont masqués. Les octets des fichiers joints n'y entrent jamais : seuls
 * leur sorte et leur taille sont notés.
 */
final class CallTrace
{
    /**
     * @param list<array{role: string, text: string, files: int, tool: ?string}>  $messages  sans la consigne
     * @param list<array{name: string, description: string, parameters: ?string}> $tools     les outils proposés au modèle ; leurs paramètres en JSON
     * @param list<array{name: string, arguments: string}>                        $toolCalls les outils que la réponse demande ; leurs arguments en JSON
     */
    public function __construct(
        public readonly string $callId,
        public readonly \DateTimeImmutable $recordedAt,
        public readonly ?string $system,
        public readonly array $messages,
        public readonly array $tools,
        public readonly ?string $answer,
        public readonly array $toolCalls,
        public readonly ?string $finish,
        public readonly ?string $request,
        public readonly ?string $response,
    ) {
    }
}
