<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Agent;

use ArnaudMoncondhuy\Synapse\Fence;
use Symfony\AI\Platform\Result\ToolCall;

/**
 * Un appel d'outil tel que la personne peut l'accepter : ses arguments, noms compris, perdent les
 * signes qu'elle ne verrait pas, et c'est cet appel-là qui se montre, se garde et s'exécute. Ce qui
 * sert à tromper ne se nettoie pas : l'appel est refusé.
 *
 * @internal
 */
final class AcceptedArguments
{
    public const string UNWRITABLE = 'Pas fait : cette demande porte une valeur qui ne s\'écrit pas (un nombre hors limites, un texte abîmé), et la personne ne pourrait pas la lire. Refais-la avec une valeur ordinaire.';

    public const string DISGUISED = 'Pas fait : cette demande porte %s dans %s, et la personne ne lirait pas ce qu\'elle accepte. Refais-la en texte simple.';

    public const string CONFUSED = 'Pas fait : cette demande porte deux champs qui se lisent pareil, « %s ». Refais-la avec un seul.';

    /**
     * L'appel à montrer à la personne, ou la phrase qui dit au modèle pourquoi il ne se montre pas.
     */
    public static function of(ToolCall $call): ToolCall|string
    {
        if (false === json_encode($call->getArguments())) {
            return self::UNWRITABLE;
        }

        $arguments = self::cleaned($call->getArguments());

        if (\is_string($arguments)) {
            return $arguments;
        }

        /* @var array<string, mixed> $arguments */
        return $arguments === $call->getArguments() ? $call : new ToolCall($call->getId(), $call->getName(), $arguments, $call->getSignature());
    }

    /**
     * @param array<mixed> $arguments
     * @param string       $within    le champ qui les porte, suivi d'un point ; vide pour ceux de l'appel
     *
     * @return array<mixed>|string
     */
    private static function cleaned(array $arguments, string $within = ''): array|string
    {
        $cleaned = $read = [];

        foreach ($arguments as $name => $value) {
            $path = $within.$name;

            if (\is_string($name)) {
                if (null !== $deceit = Fence::deceit($name)) {
                    return \sprintf(self::DISGUISED, $deceit, 'le nom du champ « '.Fence::name($path).' »');
                }

                $name = Fence::undisguised($name);
            }

            if (isset($read[$shown = '' === $within ? Fence::name((string) $name) : self::within((string) $name)])) {
                return \sprintf(self::CONFUSED, Fence::name($path));
            }

            $read[$shown] = true;

            if (\is_string($value)) {
                if (null !== $deceit = Fence::deceit($value)) {
                    return \sprintf(self::DISGUISED, $deceit, 'le champ « '.Fence::name($path).' »');
                }

                $value = Fence::undisguised($value);
            } elseif (\is_array($value)) {
                $value = self::cleaned($value, $within.$name.'.');

                if (\is_string($value)) {
                    return $value;
                }
            }

            $cleaned[$name] = $value;
        }

        return $cleaned;
    }

    /**
     * Le nom d'un champ tel qu'il se lit à l'intérieur d'une valeur, où il s'écrit en entier.
     */
    private static function within(string $name): string
    {
        return trim(preg_replace('/\s+/u', ' ', $name) ?? $name);
    }
}
