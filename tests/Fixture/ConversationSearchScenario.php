<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture;

use ArnaudMoncondhuy\Synapse\Conversation;
use ArnaudMoncondhuy\Synapse\ConversationMessage;
use ArnaudMoncondhuy\Synapse\ConversationQuery;
use ArnaudMoncondhuy\Synapse\Conversations;
use ArnaudMoncondhuy\Synapse\MessageRole;
use ArnaudMoncondhuy\Synapse\ThreadState;
use PHPUnit\Framework\Assert;

/**
 * Les mêmes fils et la même recherche de fils, pour chaque rangement des conversations : en
 * mémoire comme dans la base, ils répondent pareil.
 */
final class ConversationSearchScenario
{
    public const string MAIN = '0193f3a4-0000-7000-8000-00000000e001';

    public const string CARD = '0193f3a4-0000-7000-8000-00000000e002';

    public const string SORTING = '0193f3a4-0000-7000-8000-00000000e003';

    public const string TRASHED_PLAIN = '0193f3a4-0000-7000-8000-00000000e004';

    public const string TRASHED_CARD = '0193f3a4-0000-7000-8000-00000000e005';

    public const string OTHER_ACCOUNT = '0193f3a4-0000-7000-8000-00000000e006';

    public const string NO_ACCOUNT = '0193f3a4-0000-7000-8000-00000000e007';

    public const string SAME_TIME = '0193f3a4-0000-7000-8000-00000000e008';

    /**
     * Six fils au compte 1 — le principal et un autre sans fiche, actifs au même moment, un sur la
     * fiche 7, un d'un autre usage sur la fiche 8, deux à la corbeille —, un au compte 2, un sans
     * compte.
     */
    public static function fill(Conversations $kept): void
    {
        $at = static fn (string $time): \DateTimeImmutable => new \DateTimeImmutable('2026-12-21 '.$time);

        foreach ([
            [self::MAIN, 'compte-1', null, 'chat', '10:00', null, true],
            [self::CARD, 'compte-1', 'fiche:7', 'chat', '12:00', null, false],
            [self::SORTING, 'compte-1', 'fiche:8', 'sorting', '11:00', null, false],
            [self::TRASHED_PLAIN, 'compte-1', null, 'chat', '09:00', '13:00', false],
            [self::TRASHED_CARD, 'compte-1', 'fiche:7', 'chat', '08:00', '14:00', false],
            [self::OTHER_ACCOUNT, 'compte-2', null, 'chat', '15:00', null, false],
            [self::NO_ACCOUNT, null, null, 'chat', '16:00', null, false],
            [self::SAME_TIME, 'compte-1', null, 'chat', '10:00', null, false],
        ] as [$id, $account, $subject, $purpose, $active, $trashed, $main]) {
            $kept->add(new Conversation($id, $account, $subject, $purpose, 'Fil', $at('07:00'), $at($active), null === $trashed ? null : $at($trashed), main: $main));
        }

        $kept->replaceFrom(self::CARD, 0, [new ConversationMessage('0193f3a4-0000-7000-8000-00000000e101', self::CARD, 0, MessageRole::User, ['parts' => [['type' => 'text', 'text' => 'Le devis de l\'été']]], $at('12:00'))]);
    }

    public static function find(Conversations $kept): void
    {
        $ids = static fn (ConversationQuery $query, ?string $account = 'compte-1'): array => array_map(static fn (Conversation $conversation): string => $conversation->id, $kept->findConversations($account, $query));

        Assert::assertSame([self::CARD, self::SORTING, self::SAME_TIME, self::MAIN], $ids(new ConversationQuery()), 'tous les fils du compte hors corbeille, sur toutes ses fiches, du plus récemment actif ; à égalité, par identifiant décroissant');
        Assert::assertSame([self::MAIN, self::CARD, self::SORTING, self::SAME_TIME], $ids(new ConversationQuery(mainFirst: true)), 'le fil principal d\'abord');
        Assert::assertSame([self::SAME_TIME, self::MAIN], $ids(new ConversationQuery(withoutSubject: true)), 'ceux sans fiche');
        Assert::assertSame([self::CARD], $ids(new ConversationQuery(subject: 'fiche:7')));
        Assert::assertSame([self::CARD, self::TRASHED_CARD], $ids(new ConversationQuery(ThreadState::Any, 'fiche:7')));
        Assert::assertSame([self::TRASHED_CARD, self::TRASHED_PLAIN], $ids(new ConversationQuery(ThreadState::Trashed)), 'la corbeille, du dernier jeté au premier');
        Assert::assertSame([self::TRASHED_PLAIN], $ids(new ConversationQuery(ThreadState::Trashed, trashedBefore: new \DateTimeImmutable('2026-12-21 14:00'))), 'jetés avant un moment, exclu');
        Assert::assertSame([self::TRASHED_PLAIN], $ids(new ConversationQuery(ThreadState::Any, trashedBefore: new \DateTimeImmutable('2026-12-21 13:30'))), 'un fil hors de la corbeille n\'a pas été jeté');
        Assert::assertSame([self::SORTING], $ids(new ConversationQuery(purpose: 'sorting')));
        Assert::assertSame([self::CARD, self::SORTING], $ids(new ConversationQuery(limit: 2)));
        Assert::assertSame([self::SORTING, self::SAME_TIME], $ids(new ConversationQuery(limit: 2, offset: 1)), 'la suite, sans les premiers');
        Assert::assertSame([self::SAME_TIME, self::MAIN], $ids(new ConversationQuery(offset: 2)));
        Assert::assertSame([self::CARD], $ids(new ConversationQuery(words: ' ÉTÉ ')), 'des mots d\'un message, sur toutes les fiches');
        Assert::assertSame([self::CARD, self::SORTING, self::SAME_TIME, self::MAIN], $ids(new ConversationQuery(words: 'fil')), 'ou du titre');
        Assert::assertSame([self::MAIN], $ids(new ConversationQuery(withoutSubject: true, mainFirst: true, limit: 1)), 'le fil principal, ou à défaut le dernier sans fiche');
        Assert::assertSame([self::OTHER_ACCOUNT], $ids(new ConversationQuery(), 'compte-2'), 'chaque compte ne lit que ses fils');
        Assert::assertSame([self::NO_ACCOUNT], $ids(new ConversationQuery(), null), 'nul : les fils sans compte');
        Assert::assertSame([], $ids(new ConversationQuery(), 'compte-3'));

        $found = $kept->findConversations('compte-1', new ConversationQuery(subject: 'fiche:8'));
        Assert::assertSame(['fiche:8', 'sorting', '2026-12-21 11:00'], [$found[0]->subject, $found[0]->purpose, $found[0]->lastActiveAt->format('Y-m-d H:i')]);
    }
}
