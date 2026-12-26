<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * L'outil d'un serveur MCP distant n'a rien rendu au code qui l'appelait. Le message ne porte ni
 * secret, ni texte écrit par le serveur ; la panne, elle, va au journal.
 */
final class RemoteToolFailed extends \RuntimeException
{
    /** Le serveur ne donne pas cet outil : il est en panne, ne le connaît pas, ou n'est pas ouvert à ce compte. */
    public const string ABSENT = 'absent';

    /** Le droit manque, l'outil est coupé, la personne ne le laisse pas servir sans son accord, ou il ne fait pas que lire. */
    public const string REFUSED = 'refused';

    /** L'appel est parti et n'a pas abouti. */
    public const string UNREACHABLE = 'unreachable';

    /** Le serveur a répondu que l'outil a échoué. */
    public const string ERROR = 'error';

    /**
     * @param self::ABSENT|self::REFUSED|self::UNREACHABLE|self::ERROR $reason
     */
    public function __construct(
        public readonly string $reason,
        string $message,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
