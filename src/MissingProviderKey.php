<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * La clé d'un fournisseur, que l'application donne par {@see ProviderKeys} ou par sa configuration,
 * manque ou ne peut pas servir : aucune demande n'est partie. Son message ne porte rien de la clé,
 * ni de l'erreur que l'application a levée.
 */
final class MissingProviderKey extends \RuntimeException
{
    private function __construct(public readonly string $platform, string $message)
    {
        parent::__construct($message);
    }

    public static function none(string $platform): self
    {
        return new self($platform, \sprintf('La clé de « %s » manque : l\'application n\'en a pas enregistré.', $platform));
    }

    /**
     * @param string $setting la clé de configuration qui ne donne qu'un texte vide
     */
    public static function blank(string $platform, string $setting): self
    {
        return new self($platform, \sprintf('« %s » ne peut pas servir : %s est vide.', $platform, $setting));
    }

    /**
     * @param class-string<\Throwable> $error le nom d'une classe anonyme se coupe avant le chemin de son fichier
     */
    public static function unread(string $platform, string $error): self
    {
        $class = explode("\0", $error)[0];
        $cut = strrpos($class, '\\');

        return new self($platform, \sprintf('La clé de « %s » n\'a pas pu être lue (%s) par le service de l\'application qui la donne.', $platform, false === $cut ? $class : substr($class, $cut + 1)));
    }

    /**
     * @param string $why ce qui ne va pas, sans rien de la clé
     */
    public static function unusable(string $platform, string $why): self
    {
        return new self($platform, \sprintf('La clé de « %s » ne peut pas servir : %s.', $platform, $why));
    }
}
