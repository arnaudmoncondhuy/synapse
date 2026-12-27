<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit\Agent;

use ArnaudMoncondhuy\Synapse\Agent\CodeNotRun;
use ArnaudMoncondhuy\Synapse\Agent\CodeRun;
use ArnaudMoncondhuy\Synapse\Agent\CodeSandbox;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\FakeSandbox;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class CodeSandboxTest extends TestCase
{
    private static FakeSandbox $fake;

    public static function setUpBeforeClass(): void
    {
        self::$fake = new FakeSandbox();
    }

    public static function tearDownAfterClass(): void
    {
        self::$fake->stop();
    }

    public function testAProgramReceivesItsFilesAndGivesBackWhatItPrintedAndMade(): void
    {
        $sandbox = new CodeSandbox(self::$fake->socket);

        self::assertSame("a.csv = x;y\nnotes.txt = vu", $sandbox->run('files', ['a.csv' => 'x;y', 'notes.txt' => 'vu'])->stdout);

        $heavy = random_bytes(3_000_000);
        $run = $sandbox->run(FakeSandbox::answering('', ['graphique.png' => $heavy], ['stderr' => 'Attention', 'exit_code' => 1, 'stopped' => 'time', 'ignored' => [['name' => 'lien', 'reason' => 'kind']]]));
        self::assertEquals(new CodeRun('', 'Attention', 1, CodeRun::TIME, ['graphique.png' => $heavy], [['name' => 'lien', 'reason' => 'kind']]), $run, 'une grosse réponse arrive entière');
    }

    #[TestWith(['empty', CodeSandbox::DOWN])]
    #[TestWith(['broken', CodeSandbox::DOWN])]
    #[TestWith(['silent', CodeSandbox::LATE])]
    #[TestWith(['refused', 'le bac à sable refuse la demande. Le code fait de 1 à 100000 octets.'])]
    public function testASandboxThatFailsIsAnOrdinaryFailureToldInPlainWords(string $code, string $told): void
    {
        $this->expectExceptionObject(new CodeNotRun($told));

        new CodeSandbox(self::$fake->socket, 0.4)->run($code);
    }

    #[TestWith([null])]
    #[TestWith([''])]
    #[TestWith(['/nulle/part/socket'])]
    public function testASandboxThatIsNotThereIsAnOrdinaryFailureToo(?string $socket): void
    {
        $this->expectExceptionObject(new CodeNotRun(CodeSandbox::DOWN));

        new CodeSandbox($socket)->run('print(1)');
    }

    public function testFilesTooHeavyForTheSandboxAreSaidBeforeTheyLeave(): void
    {
        $this->expectExceptionObject(new CodeNotRun(CodeSandbox::TOO_HEAVY));

        new CodeSandbox(self::$fake->socket)->run('files', ['a.csv' => str_repeat('a', CodeSandbox::MAX_FILES_SIZE + 1)]);
    }
}
