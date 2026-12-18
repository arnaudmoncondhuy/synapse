<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Agent;

use ArnaudMoncondhuy\Synapse\ToldFailure;
use Symfony\AI\Agent\Toolbox\Exception\InvalidToolCallArgumentsException;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

/**
 * Ce que le modèle lit quand un outil a levé au lieu de répondre, à l'assistant comme au serveur
 * MCP : ce qui a échoué, et quoi faire, en français.
 *
 * Le message d'une panne imprévue n'est jamais recopié : il peut contenir du SQL, un chemin, une
 * donnée. Il va au journal, pas au modèle. Une panne peut survenir après une première écriture :
 * la phrase générique ne promet donc pas que rien n'a changé.
 */
final class ToolFailure
{
    /** Le début de chaque phrase que {@see toldFor()} rend, et d'aucun résultat qui a abouti. */
    private const array OPENINGS = ['Rien n\'a été fait : ', 'L\'outil « '];

    /**
     * Ce résultat est-il la phrase d'une panne ? Un outil qui commencerait son propre résultat de
     * la même façon serait pris pour une panne : il n'y en a aucun dans ce paquet.
     */
    public static function told(string $result): bool
    {
        foreach (self::OPENINGS as $opening) {
            if (str_starts_with($result, $opening) && ('L\'outil « ' !== $opening || 1 === preg_match('/^L\'outil « [^»]+ » (n\'a pas pu joindre|a échoué)/u', $result))) {
                return true;
            }
        }

        return false;
    }

    public static function toldFor(string $tool, \Throwable $failure): string
    {
        $cause = self::rootCause($failure);

        return match (true) {
            $cause instanceof ToldFailure => \sprintf('Rien n\'a été fait : %s', $cause->getMessage()),
            $cause instanceof AccessDeniedException => 'Rien n\'a été fait : la personne n\'a pas le droit de faire cette action. Dis-le-lui simplement, sans réessayer.',
            null !== ($refusal = self::argumentRefusal($cause)) => \sprintf('Rien n\'a été fait : paramètres refusés (%s). Corrige-les d\'après la description de l\'outil, puis rappelle-le.', $refusal),
            $cause instanceof TransportExceptionInterface => \sprintf('L\'outil « %s » n\'a pas pu joindre le service qu\'il interroge. Dis à la personne que l\'information n\'est pas disponible pour l\'instant ; ne réessaie pas plus d\'une fois.', $tool),
            default => \sprintf('L\'outil « %s » a échoué sur une panne interne. Il n\'a peut-être rien fait, ou seulement une partie : relis ce qu\'il devait changer avant de réessayer, et dis à la personne ce qui n\'a pas abouti. Ne prétends jamais que c\'est fait.', $tool),
        };
    }

    /**
     * Ce qu'il faut dire d'un paramètre refusé, ou nul si la panne n'en est pas un. Une erreur de
     * type n'en est un que si elle vise l'appel de l'outil lui-même : ailleurs, c'est un défaut du
     * code, dont le message ne regarde pas le modèle.
     */
    private static function argumentRefusal(\Throwable $cause): ?string
    {
        if ($cause instanceof InvalidToolCallArgumentsException || $cause instanceof \ValueError) {
            return $cause->getMessage();
        }

        if ($cause instanceof \TypeError && 1 === preg_match('/::__invoke\(\): (Argument #\d+ \(\$\w+\) .+?)(?:, called in .*)?$/s', $cause->getMessage(), $match)) {
            return $match[1];
        }

        return null;
    }

    /**
     * La bibliothèque enveloppe la vraie panne : c'est la première qui dit ce qui s'est passé.
     */
    private static function rootCause(\Throwable $failure): \Throwable
    {
        $cause = $failure;

        while (null !== $cause->getPrevious() && !self::speaksForItself($cause)) {
            $cause = $cause->getPrevious();
        }

        return $cause;
    }

    private static function speaksForItself(\Throwable $failure): bool
    {
        return $failure instanceof ToldFailure || $failure instanceof AccessDeniedException || $failure instanceof InvalidToolCallArgumentsException;
    }
}
