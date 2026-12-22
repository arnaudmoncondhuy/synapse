<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Un serveur MCP ne s'ajoute ou ne se connecte pas. Le message est une phrase pour la personne : il
 * ne porte ni secret, ni texte écrit par le serveur.
 */
final class AddedServerRefused extends \RuntimeException
{
    /** Le nom, l'adresse, la clé ou un autre champ n'a pas la forme attendue. */
    public const string INVALID = 'invalid';

    /** L'adresse mène à un réseau interne, ou n'est pas en https. */
    public const string ADDRESS = 'address';

    /** La personne a déjà autant de serveurs que l'application en permet. */
    public const string TOO_MANY = 'too_many';

    /** Ce compte n'a pas ce serveur. */
    public const string UNKNOWN = 'unknown';

    /** Le serveur ne répond pas, ou pas comme un serveur MCP. */
    public const string UNREACHABLE = 'unreachable';

    /** Le serveur ne reconnaît pas la clé ou la connexion. */
    public const string DENIED = 'denied';

    /** Le serveur ne propose pas de connexion par OAuth que le paquet sait mener. */
    public const string NO_OAUTH = 'no_oauth';

    /** Le serveur n'inscrit pas les applications tout seul : il faut un identifiant de client. */
    public const string CLIENT_NEEDED = 'client_needed';

    /** Le retour de connexion ne répond à aucune demande en cours de ce compte. */
    public const string STALE = 'stale';

    public function __construct(
        public readonly string $reason,
        string $message,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
