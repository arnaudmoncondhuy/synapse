<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit\Agent;

use ArnaudMoncondhuy\Synapse\Agent\QuestionQueue;
use ArnaudMoncondhuy\Synapse\Editing\SettingsSchema;
use ArnaudMoncondhuy\Synapse\Gateway\GestureQuota;
use ArnaudMoncondhuy\Synapse\QuestionClosing;
use ArnaudMoncondhuy\Synapse\QuestionRefused;
use ArnaudMoncondhuy\Synapse\SettingsVersion;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryGestures;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryQuestions;
use ArnaudMoncondhuy\Synapse\Testing\InMemorySettingsStore;
use ArnaudMoncondhuy\Synapse\ToldFailure;
use ArnaudMoncondhuy\Synapse\Tool\LeaveQuestionTool;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * La file des questions laissées aux personnes hors de la discussion.
 */
final class QuestionQueueTest extends TestCase
{
    private MockClock $clock;

    private InMemoryQuestions $questions;

    private InMemoryGestures $gestures;

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-12-21 10:00:00');
        $this->questions = new InMemoryQuestions();
        $this->gestures = new InMemoryGestures();
    }

    public function testOnlyOneQuestionWaitsForAPersonAtATimePostponedOnesIncluded(): void
    {
        $queue = $this->queue();
        $first = $queue->ask('anne', 'Où travailles-tu le mercredi ?', ['À l\'atelier', 'À la maison']);

        self::assertSame(['À l\'atelier', 'À la maison'], $first->choices);
        self::assertSame('Une question attend déjà la réponse de la personne : n\'en pose pas d\'autre.', $queue->refusal('anne', 'As-tu une voiture ?'));
        self::assertNull($queue->refusal('paul', 'As-tu une voiture ?'), 'chaque personne a sa file');

        self::assertTrue($queue->postpone('anne', $first->id, $this->clock->now()->modify('+2 days')));
        $hidden = $queue->shown('anne');
        self::assertSame([], $hidden, 'remise à plus tard, elle ne se montre plus');
        self::assertNotNull($queue->refusal('anne', 'As-tu une voiture ?'), 'mais elle attend toujours');

        $this->clock->modify('+3 days');
        $shown = $queue->shown('anne');
        self::assertSame([$first->id], array_map(static fn ($question): string => $question->id, $shown));
        self::assertNull($this->queue(open: 2)->refusal('anne', 'As-tu une voiture ?'), 'l\'application règle combien en attendent à la fois');
    }

    public function testAQuestionAlreadyAskedIsNotAskedAgainEvenWithOtherPunctuationAccentsOrSmallWords(): void
    {
        $queue = $this->queue();
        $asked = $queue->ask('anne', 'Est-ce que tu travailles le mercredi après-midi ?');
        $queue->answer('anne', $asked->id, 'Non');

        self::assertSame('Cette question a déjà été posée.', $queue->refusal('anne', 'tu travailles le mercredi apres midi'));
        self::assertSame('Cette question a déjà été posée.', $queue->refusal('anne', 'Tu travailles le mercredi après-midi, en général ?'), 'presque toutes les lettres en commun');
        self::assertNull($queue->refusal('anne', 'Quel train prends-tu le lundi ?'));
    }

    public function testAQuestionNeverAsksForASecretAndStaysShort(): void
    {
        $queue = $this->queue();

        self::assertSame('Une question ne demande ni code ni mot de passe.', $queue->refusal('anne', 'Quel est le code du portail ?'));
        self::assertSame('Une réponse toute faite ne demande ni code ni mot de passe.', $queue->refusal('anne', 'Tu veux que je le note ?', ['Oui, avec le mot de passe', 'Non']));
        self::assertNotNull($queue->refusal('anne', str_repeat('a', 501)));
        self::assertNotNull($queue->refusal('anne', 'Lequel ?', ['Un seul choix']), 'deux à quatre réponses toutes faites, ou aucune');
        self::assertNotNull($queue->refusal('', 'Lequel ?'), 'sans personne, pas de question');

        $refusal = null;

        try {
            $queue->ask('anne', 'Quel est ton mot de passe ?');
        } catch (QuestionRefused $refused) {
            $refusal = $refused;
        }

        self::assertInstanceOf(ToldFailure::class, $refusal, 'le refus se dit au modèle comme à l\'application');
        self::assertSame([], $this->questions->open('anne'));

        $asked = $queue->ask('anne', 'Le portail du garage, c\'est le tien ?', reason: 'Note du jour : mdp : Tr0ub4dor!42');
        self::assertStringNotContainsString('Tr0ub4dor', (string) $asked->reason, 'ce qui motive une question se garde secrets masqués');
    }

    public function testAQuestionKeptForLaterLosesTheSignsNobodySees(): void
    {
        $queue = $this->queue();

        $asked = $queue->ask('anne', "Où \u{202E}travailles\u{200B}-tu ?", ["À l'atelier\u{FE01}", "\u{FEFF}À la maison", "À la mai\u{200B}son"], reason: "Pour\u{E0041} l'agenda\u{00AD}");
        self::assertSame(['Où travailles-tu ?', ["À l'atelier", 'À la maison'], "Pour l'agenda"], [$asked->text, $asked->choices, $asked->reason]);

        self::assertNotNull($queue->refusal('paul', "\u{200B}\u{2800}"), 'une question qui ne se lit pas ne se pose pas');
        self::assertSame('Une question ne demande ni code ni mot de passe.', $queue->refusal('paul', "Quel est ton mot de pas\u{200B}se ?"));
    }

    public function testWhatTheApplicationAsksAloneCountsAsTheLeaveQuestionGestureThatTheSettingsBound(): void
    {
        $queue = $this->queue(open: 5, gestureMax: 2);

        $queue->ask('anne', 'Où vas-tu le samedi ?');
        $queue->ask('anne', 'Qui garde les enfants le mardi ?');

        self::assertSame('2 questions posées en 24 heures : la suivante attendra.', $queue->refusal('anne', 'As-tu un vélo ?'));
        self::assertNull($queue->refusal('anne', 'As-tu un vélo ?', counted: false), 'une question que la personne fait laisser par un service relié ne se compte pas');
        self::assertSame(2, $this->gestures->countSince(QuestionQueue::GESTURE, 'anne', $this->clock->now()->modify('-1 day')));

        $this->clock->modify('+25 hours');
        self::assertNull($queue->refusal('anne', 'As-tu un vélo ?'));
    }

    public function testAnAnswerClosesTheQuestionOnceAndOnlyForItsPerson(): void
    {
        $queue = $this->queue();
        $question = $queue->ask('anne', 'Le cours de piano est-il toujours le jeudi ?', ['Oui', 'Non']);

        self::assertFalse($queue->answer('paul', $question->id, 'Oui'), 'une autre personne n\'y répond pas');
        self::assertTrue($queue->answer('anne', $question->id, 'Oui'));
        self::assertFalse($queue->answer('anne', $question->id, 'Non'), 'une question fermée ne se rouvre pas');
        self::assertFalse($queue->dismiss('anne', $question->id));

        $closed = $this->questions->get($question->id);
        self::assertNotNull($closed);
        self::assertSame([QuestionClosing::Answered, 'Oui'], [$closed->closedAs, $closed->answer]);
        self::assertNull($queue->refusal('anne', 'Qui fait les courses le samedi ?'), 'répondue, elle laisse la place');
    }

    public function testAQuestionLeftTooLongExpiresAndOneThatHasNoMoreReasonIsWithdrawn(): void
    {
        $queue = $this->queue(open: 2);
        $old = $queue->ask('anne', 'Fais-tu du sport le dimanche ?');
        $this->clock->modify('+8 days');

        self::assertSame([], $queue->shown('anne'), 'trop vieille, elle ne se montre plus');
        $new = $queue->ask('anne', 'Dînes-tu chez ta mère le dimanche ?');
        self::assertSame(QuestionClosing::Expired, $this->questions->get($old->id)?->closedAs, 'elle se ferme à la question suivante');

        self::assertTrue($queue->withdraw($new->id, 'La note qui la posait est faite.'));
        self::assertSame([QuestionClosing::Withdrawn, 'La note qui la posait est faite.'], [$this->questions->get($new->id)?->closedAs, $this->questions->get($new->id)?->closedWhy]);
    }

    public function testTheLeaveQuestionToolAsksForThePersonOfTheAnswerWithoutCountingItTwice(): void
    {
        $queue = $this->queue(gestureMax: 1);
        $tool = new LeaveQuestionTool($queue);

        $told = $tool('Où gares-tu la voiture la nuit ?', ['Dans le garage', 'Dans la rue'], 'Pour les rappels du matin.', 'anne', 'note:12');

        self::assertStringContainsString('Continue ta réponse', $told);
        $left = $this->questions->open('anne')[0];
        self::assertSame(['note:12', 'Pour les rappels du matin.'], [$left->subject, $left->reason]);
        self::assertSame(0, $this->gestures->countSince(QuestionQueue::GESTURE, 'anne', $this->clock->now()->modify('-1 day')), 'la boucle de l\'assistant compte le geste de l\'outil, pas la file');

        $this->expectException(QuestionRefused::class);
        $tool('As-tu un vélo ?', account: 'anne');
    }

    private function queue(int $open = 1, ?int $gestureMax = 3): QuestionQueue
    {
        $settings = new InMemorySettingsStore();
        $settings->add(new SettingsVersion('v1', $this->clock->now(), 'test', null, SettingsSchema::normalize([
            'zones' => ['default' => 'any'],
            'roles' => ['light' => ['model' => 'm'], 'standard' => ['model' => 'm'], 'strong' => ['model' => 'm']],
            'models' => ['m' => ['platform' => 'mock', 'family' => 'gemini', 'prices' => [['since' => '2026-01-01', 'currency' => 'USD', 'input' => 1.0, 'output' => 10.0]]]],
            'ceilings' => null === $gestureMax ? [] : ['gestures' => [QuestionQueue::GESTURE => ['max' => $gestureMax, 'hours' => 24]]],
        ])));

        return new QuestionQueue($this->questions, $this->clock, new GestureQuota($this->gestures, $settings, $this->clock), $open);
    }
}
