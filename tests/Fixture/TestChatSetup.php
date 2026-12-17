<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture;

use ArnaudMoncondhuy\Synapse\ChatSetup;
use ArnaudMoncondhuy\Synapse\Conversation;
use ArnaudMoncondhuy\Synapse\Purpose;

/**
 * Une personne qu'on change d'un test à l'autre, et un sujet qui lui est fermé.
 */
final class TestChatSetup implements ChatSetup
{
    public const string CLOSED = 'ferme';

    public ?string $account = 'anne';

    public function account(): ?string
    {
        return $this->account;
    }

    public function allows(?string $subject): bool
    {
        return self::CLOSED !== $subject;
    }

    public function purpose(?string $subject): Purpose
    {
        return TestPurpose::Chat;
    }

    public function instructions(Conversation $conversation): string
    {
        return 'Tu aides la personne.';
    }

    public function capabilities(Conversation $conversation): array
    {
        return [];
    }

    public function tools(Conversation $conversation): ?array
    {
        return null;
    }
}
