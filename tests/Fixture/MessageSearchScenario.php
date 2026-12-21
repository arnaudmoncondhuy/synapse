<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture;

use ArnaudMoncondhuy\Synapse\Conversation;
use ArnaudMoncondhuy\Synapse\Conversation\MessageCodec;
use ArnaudMoncondhuy\Synapse\ConversationMessage;
use ArnaudMoncondhuy\Synapse\Conversations;
use ArnaudMoncondhuy\Synapse\MessageQuery;
use ArnaudMoncondhuy\Synapse\MessageRole;
use ArnaudMoncondhuy\Synapse\ThreadState;
use PHPUnit\Framework\Assert;
use Symfony\AI\Platform\Message\Content\Document;
use Symfony\AI\Platform\Message\Message;

/**
 * Les mêmes fils, la même recherche et le même changement de données, pour chaque rangement des
 * conversations : en mémoire comme dans la base, ils répondent pareil.
 */
final class MessageSearchScenario
{
    public const string PAIN = '0193f3a4-0000-7000-8000-00000000c001';

    public const string NOTED = '0193f3a4-0000-7000-8000-00000000c002';

    public const string SUMMER = '0193f3a4-0000-7000-8000-00000000c003';

    public const string TOMORROW = '0193f3a4-0000-7000-8000-00000000c004';

    public const string FINE = '0193f3a4-0000-7000-8000-00000000c005';

    public const string TRASHED = '0193f3a4-0000-7000-8000-00000000c006';

    public const string ELSEWHERE = '0193f3a4-0000-7000-8000-00000000c007';

    public const string SURE = '0193f3a4-0000-7000-8000-00000000c008';

    public const string PLAIN_THREAD = '0193f3a4-0000-7000-8000-00000000d001';

    public const string CARD_THREAD = '0193f3a4-0000-7000-8000-00000000d002';

    public const string TRASHED_THREAD = '0193f3a4-0000-7000-8000-00000000d003';

    public const string OTHER_THREAD = '0193f3a4-0000-7000-8000-00000000d004';

    /**
     * Trois fils au compte 1 — l'un sans fiche, l'un sur la fiche 7, l'un à la corbeille — et un
     * au compte 2.
     */
    public static function fill(Conversations $kept): void
    {
        $at = static fn (string $time): \DateTimeImmutable => new \DateTimeImmutable('2026-12-17 '.$time);
        $user = static function (string $id, string $thread, int $position, string $text, string $time, array $extra = []) use ($at): ConversationMessage {
            $encoded = MessageCodec::encode(Message::ofUser($text));
            \assert(null !== $encoded);

            return new ConversationMessage($id, $thread, $position, MessageRole::User, $extra + $encoded[1], $at($time));
        };
        $answer = static fn (string $id, string $thread, int $position, string $text, string $time, array $data = []): ConversationMessage => new ConversationMessage($id, $thread, $position, MessageRole::Assistant, ['text' => $text, 'calls' => []] + ([] === $data ? [] : ['data' => $data]), $at($time));

        foreach ([[self::PLAIN_THREAD, 'compte-1', null], [self::CARD_THREAD, 'compte-1', 'fiche:7'], [self::TRASHED_THREAD, 'compte-1', null], [self::OTHER_THREAD, 'compte-2', null]] as [$id, $account, $subject]) {
            $kept->add(new Conversation($id, $account, $subject, 'chat', 'Fil', $at('09:00:00'), $at('09:00:00')));
        }

        $withFile = MessageCodec::encode(Message::ofUser('Rappelle-moi le pain', new Document('%PDF-1.4 liste', 'application/pdf', 'liste.pdf')));
        \assert(null !== $withFile);

        $kept->replaceFrom(self::PLAIN_THREAD, 0, [
            new ConversationMessage(self::PAIN, self::PLAIN_THREAD, 0, MessageRole::User, $withFile[1], $at('10:00:00')),
            $answer(self::NOTED, self::PLAIN_THREAD, 1, 'C\'est noté : « pain » à acheter.', '10:01:00', ['gestures' => [['label' => 'Noté : pain']]]),
            $user(self::SUMMER, self::PLAIN_THREAD, 2, 'Où sera l\'été ?', '10:02:00', ['dictated' => true]),
            $answer(self::SURE, self::PLAIN_THREAD, 3, 'Sûr à 100 % : au jardin_bas.', '10:02:30'),
        ]);
        $kept->replaceFrom(self::CARD_THREAD, 0, [
            $user(self::TOMORROW, self::CARD_THREAD, 0, 'Rappelle-moi le pain demain', '10:03:00'),
            $answer(self::FINE, self::CARD_THREAD, 1, 'Bien.', '10:03:30', ['report' => null, 'waiting' => 'oui']),
        ]);
        $kept->replaceFrom(self::TRASHED_THREAD, 0, [$user(self::TRASHED, self::TRASHED_THREAD, 0, 'Rappelle-moi le pain, encore', '10:04:00')]);
        $kept->update(($kept->find(self::TRASHED_THREAD) ?? throw new \LogicException())->trashed($at('11:00:00')));
        $kept->replaceFrom(self::OTHER_THREAD, 0, [$user(self::ELSEWHERE, self::OTHER_THREAD, 0, 'Rappelle-moi le pain', '10:05:00')]);
    }

    public static function search(Conversations $kept): void
    {
        $ids = static fn (MessageQuery $query, ?string $account = 'compte-1'): array => array_map(static fn (ConversationMessage $message): string => $message->id, $kept->findMessages($account, $query));

        Assert::assertSame([self::PAIN, self::TOMORROW], $ids(new MessageQuery(MessageRole::User, 'pain')), 'ce que la personne a dit, dans les fils du compte hors corbeille');
        Assert::assertSame([self::TRASHED], $ids(new MessageQuery(MessageRole::User, 'pain', threads: ThreadState::Trashed)));
        Assert::assertSame([self::PAIN, self::TOMORROW, self::TRASHED], $ids(new MessageQuery(MessageRole::User, 'pain', threads: ThreadState::Any)));
        Assert::assertSame([self::ELSEWHERE], $ids(new MessageQuery(MessageRole::User, 'pain'), 'compte-2'), 'chaque compte ne lit que ses fils');
        Assert::assertSame([], $ids(new MessageQuery(MessageRole::User, 'pain'), null));
        Assert::assertSame([self::PAIN], $ids(new MessageQuery(MessageRole::User, 'pain', excludedSubjects: ['fiche:7', 'fiche:8'])), 'un fil sans fiche n\'est jamais écarté');
        Assert::assertSame([self::NOTED, self::SURE, self::FINE], $ids(new MessageQuery(MessageRole::Assistant)));

        Assert::assertSame([self::TOMORROW], $ids(new MessageQuery(startingWith: 'Rappelle-moi le pain d')));
        Assert::assertSame([], $ids(new MessageQuery(startingWith: 'pain')), 'commencer par n\'est pas contenir');
        Assert::assertSame([self::NOTED], $ids(new MessageQuery(containing: '« pain »')), 'les accents et les guillemets se cherchent tels qu\'écrits');
        Assert::assertSame([self::SUMMER], $ids(new MessageQuery(containing: 'l\'été')));
        Assert::assertSame([self::SURE], $ids(new MessageQuery(containing: '100 %')), 'le pourcentage est une lettre comme une autre');
        Assert::assertSame([], $ids(new MessageQuery(containing: 'p_in')), 'le trait bas aussi');
        Assert::assertSame([self::SURE], $ids(new MessageQuery(containing: 'jardin_bas')));
        Assert::assertSame([], $ids(new MessageQuery(containing: 'liste.pdf')), 'le nom d\'une pièce jointe n\'est pas le texte du message');

        Assert::assertSame([self::NOTED], $ids(new MessageQuery(withData: 'gestures')));
        Assert::assertSame([self::FINE], $ids(new MessageQuery(withData: 'waiting')));
        Assert::assertSame([], $ids(new MessageQuery(withData: 'report')), 'une clé à la valeur nulle ne compte pas');

        Assert::assertSame([self::SUMMER, self::SURE, self::TOMORROW], $ids(new MessageQuery(threads: ThreadState::Any, since: new \DateTimeImmutable('2026-12-17 10:02:00'), before: new \DateTimeImmutable('2026-12-17 10:03:30'))), 'à partir d\'un moment compris, avant un autre');
        Assert::assertSame([self::PAIN, self::TOMORROW], $ids(new MessageQuery(ids: [self::TOMORROW, self::PAIN, self::ELSEWHERE, 'pas-un-uuid'])), 'parmi des identifiants, ceux du compte');
        Assert::assertSame([], $ids(new MessageQuery(ids: [])));
        Assert::assertSame([self::TOMORROW, self::FINE], $ids(new MessageQuery(conversation: self::CARD_THREAD)));
        Assert::assertSame([], $ids(new MessageQuery(conversation: self::OTHER_THREAD)));
        Assert::assertSame([self::TRASHED, self::FINE], $ids(new MessageQuery(threads: ThreadState::Any, newestFirst: true, limit: 2)), 'du plus récent, au plus deux');
        Assert::assertSame([self::TOMORROW], $ids(new MessageQuery(MessageRole::User, 'pain', excludedSubjects: [], newestFirst: true, limit: 1)), 'le dernier message de la personne qui contient un morceau');

        $found = $kept->findMessages('compte-1', new MessageQuery(ids: [self::PAIN, self::NOTED, self::SUMMER]));
        Assert::assertSame('Rappelle-moi le pain', $found[0]->text);
        Assert::assertArrayNotHasKey('data', $found[0]->files()[1], 'sans le contenu des pièces jointes');
        Assert::assertSame('liste.pdf', $found[0]->files()[1]['name']);
        Assert::assertSame([['label' => 'Noté : pain']], $found[1]->data()['gestures']);
        Assert::assertSame([false, true], [$found[0]->dictated(), $found[2]->dictated()]);
        Assert::assertEquals(new \DateTimeImmutable('2026-12-17 10:01:00'), $found[1]->createdAt);
    }

    public static function change(Conversations $kept): void
    {
        $read = static fn (string $id): ConversationMessage => $kept->message($id) ?? throw new \LogicException();
        $before = $read(self::PAIN);

        Assert::assertTrue($kept->replaceData(self::PAIN, ['report' => 'Pain noté', 'gestures' => [['label' => 'Noté : pain']]]));
        $after = $read(self::PAIN);
        Assert::assertSame(['report' => 'Pain noté', 'gestures' => [['label' => 'Noté : pain']]], $after->data());
        Assert::assertSame([$before->text, $before->parts(), $before->position, $before->role], [$after->text, $after->parts(), $after->position, $after->role], 'le message ne bouge pas');
        Assert::assertEquals($before->createdAt, $after->createdAt);
        Assert::assertSame('%PDF-1.4 liste', $kept->attachment(self::PLAIN_THREAD, self::PAIN, 1)?->bytes, 'sa pièce jointe reste');
        Assert::assertSame([self::PAIN, self::NOTED], array_map(static fn (ConversationMessage $message): string => $message->id, $kept->findMessages('compte-1', new MessageQuery(withData: 'gestures'))), 'la recherche suit les données nouvelles');
        Assert::assertSame([self::PAIN], array_map(static fn (ConversationMessage $message): string => $message->id, $kept->findMessages('compte-1', new MessageQuery(withData: 'report'))));

        Assert::assertTrue($kept->replaceData(self::NOTED, []));
        Assert::assertSame([], $read(self::NOTED)->data(), 'vides, le message n\'en a plus');
        Assert::assertSame('C\'est noté : « pain » à acheter.', $read(self::NOTED)->text);
        Assert::assertFalse($kept->replaceData('0193f3a4-0000-7000-8000-00000000cfff', ['report' => 'x']), 'un message inconnu ne change pas');
        Assert::assertCount(4, $kept->messages(self::PLAIN_THREAD));
    }
}
