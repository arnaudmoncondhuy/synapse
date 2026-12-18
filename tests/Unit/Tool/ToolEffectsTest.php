<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit\Tool;

use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;

final class ToolEffectsTest extends TestCase
{
    public function testEveryToolOfThePackageDeclaresWhetherItReadsWritesOrDestroys(): void
    {
        $files = glob(\dirname(__DIR__, 3).'/src/Tool/*Tool.php') ?: [];
        self::assertNotEmpty($files);

        foreach ($files as $file) {
            $class = 'ArnaudMoncondhuy\\Synapse\\Tool\\'.basename($file, '.php');
            self::assertTrue(class_exists($class), $class.' existe');

            foreach (new \ReflectionClass($class)->getAttributes(AsTool::class) as $attribute) {
                $hints = $attribute->newInstance()->effectHints;
                self::assertNotNull($hints->readOnlyHint, $class.' dit s\'il ne fait que lire');
                self::assertTrue(true === $hints->readOnlyHint || null !== $hints->destructiveHint, $class.' dit, s\'il écrit, s\'il détruit');
            }
        }
    }
}
