<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit\Tool;

use ArnaudMoncondhuy\Synapse\Agent\GuardedToolbox;
use ArnaudMoncondhuy\Synapse\Agent\RunScope;
use ArnaudMoncondhuy\Synapse\Bridge\Security\PermissionToolAccess;
use ArnaudMoncondhuy\Synapse\CallContext;
use ArnaudMoncondhuy\Synapse\ScheduledTaskState;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryScheduledTasks;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\TestPurpose;
use ArnaudMoncondhuy\Synapse\Tool\ScheduleTaskTool;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Toolbox\Toolbox;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\Component\Clock\MockClock;

/**
 * L'assistant pose une tâche pour la personne de la réponse, jamais pour une autre, et dans des
 * bornes qu'aucun texte lu ne fait sauter.
 */
final class ScheduleTaskToolTest extends TestCase
{
    private InMemoryScheduledTasks $tasks;

    private RunScope $scope;

    private MockClock $clock;

    protected function setUp(): void
    {
        $this->tasks = new InMemoryScheduledTasks();
        $this->scope = new RunScope();
        $this->clock = new MockClock('2026-12-20 08:00:00', 'UTC');
    }

    public function testATaskIsPostedForThePersonOfTheAnswerAtTheLocalHour(): void
    {
        $said = $this->post(['title' => 'Le colis', 'instruction' => 'Regarder si le colis est arrivé.', 'at' => '2026-12-21T09:00', 'every' => 'P1D']);

        self::assertSame('C\'est programmé : « Le colis », le 21/12/2026 à 09:00, puis chaque jour (heure de Europe/Paris). La personne peut l\'arrêter quand elle veut.', $said);
        $task = $this->tasks->of('anne')[0];
        self::assertSame(['anne', 'c1', 'chat', ScheduledTaskState::Active, '2026-12-21 08:00'], [$task->account, $task->conversation, $task->purpose, $task->state, $task->nextAt?->format('Y-m-d H:i')]);
    }

    public function testTheAccountComesFromTheAnswerAndNeverFromTheModel(): void
    {
        $this->post(['title' => 'Le colis', 'instruction' => 'Regarder.', 'at' => '2026-12-21T09:00', 'account' => 'paul']);

        self::assertSame([], $this->tasks->of('paul'), 'le modèle ne pose rien au nom d\'une autre personne');
        self::assertCount(1, $this->tasks->of('anne'));
    }

    public function testTheModelIsToldToScheduleOnlyWhatThePersonAskedForOrAccepted(): void
    {
        $toolbox = new Toolbox([new ScheduleTaskTool($this->tasks, $this->scope, $this->clock, new \DateTimeZone('Europe/Paris'))]);

        self::assertStringContainsString('Ne programme rien que la personne n\'ait demandé ou accepté.', $toolbox->getTools()[0]->getDescription());
    }

    public function testATimeThatIsPastTooFarOrTooOftenIsRefused(): void
    {
        self::assertStringStartsWith('Rien n\'a été programmé : le 20/12/2026 à 08:00 est passé. Il est maintenant le 20/12/2026 à 09:00.', $this->post(['title' => 'a', 'instruction' => 'b', 'at' => '2026-12-20T08:00']));
        self::assertSame('Rien n\'a été programmé : c\'est au plus un an à l\'avance.', $this->post(['title' => 'a', 'instruction' => 'b', 'at' => '2028-12-20T08:00']));
        self::assertSame('Rien n\'a été programmé : rien ne se répète plus souvent que toutes les 60 minutes.', $this->post(['title' => 'a', 'instruction' => 'b', 'at' => '2026-12-21T08:00', 'every' => 'PT10M']));
        self::assertStringContainsString('n\'est pas une date et une heure', $this->post(['title' => 'a', 'instruction' => 'b', 'at' => 'demain']));
        self::assertSame([], $this->tasks->of('anne'));
    }

    public function testAPersonPostsOnlySoManyTasksADayAndHasOnlySoManyRunning(): void
    {
        $tool = new ScheduleTaskTool($this->tasks, $this->scope, $this->clock, new \DateTimeZone('Europe/Paris'), perDay: 3, active: 2);

        $said = [];
        for ($i = 0; $i < 3; ++$i) {
            $said[] = $this->post(['title' => 'Tâche '.$i, 'instruction' => 'b', 'at' => '2026-12-21T08:00'], $tool);
        }

        self::assertStringStartsWith('Rien n\'a été programmé : la personne a déjà 2 tâches programmées en cours, le plus permis.', $said[2]);
        $this->tasks->stop($this->tasks->of('anne')[0]->id, 'anne', $this->clock->now(), 'anne');
        self::assertStringStartsWith('C\'est programmé', $this->post(['title' => 'x', 'instruction' => 'b', 'at' => '2026-12-21T08:00'], $tool));
        $this->tasks->stop($this->tasks->of('anne')[0]->id, 'anne', $this->clock->now(), 'anne');
        self::assertStringStartsWith('Rien n\'a été programmé : 3 tâches ont déjà été programmées ces dernières vingt-quatre heures, le plus permis.', $this->post(['title' => 'y', 'instruction' => 'b', 'at' => '2026-12-21T08:00'], $tool));
    }

    public function testASecretInTheInstructionIsKeptHidden(): void
    {
        $this->post(['title' => 'Le wifi', 'instruction' => 'Rappeler le mot de passe netflix : soleil', 'at' => '2026-12-21T08:00']);

        self::assertSame('Rappeler le mot de passe netflix : •••', $this->tasks->of('anne')[0]->instruction);
    }

    public function testATaskThatPassesInTheBackgroundDoesNotSeeTheTool(): void
    {
        $toolbox = new Toolbox([new ScheduleTaskTool($this->tasks, $this->scope, $this->clock, new \DateTimeZone('Europe/Paris'))]);
        $names = static fn (CallContext $context): array => array_map(static fn ($tool): string => $tool->getName(), new GuardedToolbox($toolbox, new PermissionToolAccess(), null, null, $context)->getTools());

        self::assertSame([ScheduleTaskTool::NAME], $names(new CallContext('anne')));
        self::assertSame([], $names(new CallContext('anne', background: true)), 'une tâche qui passe ne pose pas d\'autres tâches');
    }

    /**
     * @param array<string, string> $arguments
     */
    private function post(array $arguments, ?ScheduleTaskTool $tool = null): string
    {
        $this->clock->modify('2026-12-20 08:00:00');
        $toolbox = new Toolbox([$tool ?? new ScheduleTaskTool($this->tasks, $this->scope, $this->clock, new \DateTimeZone('Europe/Paris'))]);
        $context = new CallContext('anne', conversation: 'c1');
        $guarded = new GuardedToolbox($toolbox, new PermissionToolAccess(), null, null, $context);

        return $this->scope->during(TestPurpose::Chat, $context, static fn (): string => (string) $guarded->execute(new ToolCall('t', ScheduleTaskTool::NAME, $arguments))->getResult());
    }
}
