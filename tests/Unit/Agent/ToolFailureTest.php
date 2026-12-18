<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit\Agent;

use ArnaudMoncondhuy\Synapse\Agent\ToolFailure;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\RecordNotFound;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Toolbox\Exception\InvalidToolCallArgumentsException;
use Symfony\AI\Agent\Toolbox\Exception\ToolExecutionException;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final class ToolFailureTest extends TestCase
{
    public function testAnUnexpectedFailureNeverLeaksItsMessageToTheModel(): void
    {
        $told = ToolFailure::toldFor('broken', self::wrapped(new \RuntimeException('SQLSTATE[42S02]: table secret_clients')));

        self::assertStringNotContainsString('SQLSTATE', $told);
        self::assertStringNotContainsString('secret_clients', $told);
        self::assertStringContainsString('« broken »', $told);
        self::assertStringContainsString('Ne prétends jamais que c\'est fait', $told);
    }

    public function testAFailureWrittenToBeReadIsToldAsItIs(): void
    {
        $told = ToolFailure::toldFor('broken', self::wrapped(new RecordNotFound('aucune fiche ne s\'appelle « Zoé ».')));

        self::assertSame('Rien n\'a été fait : aucune fiche ne s\'appelle « Zoé ».', $told);
    }

    public function testARefusedParameterIsNamedSoTheModelCanCorrectIt(): void
    {
        $told = ToolFailure::toldFor('broken', new InvalidToolCallArgumentsException('le paramètre « year » attend un entier'));

        self::assertStringContainsString('paramètres refusés (le paramètre « year » attend un entier)', $told);
    }

    public function testATypeErrorOnTheToolsOwnCallIsAParameterRefusalButNotElsewhere(): void
    {
        $onCall = new \TypeError('App\\Tool::__invoke(): Argument #2 ($year) must be of type int, string given, called in /var/www/vendor/x.php on line 12');
        $inside = new \TypeError('App\\Repository::find(): Argument #1 ($id) must be of type int, string given, called in /var/www/src/x.php');

        self::assertStringContainsString('paramètres refusés (Argument #2 ($year) must be of type int, string given)', ToolFailure::toldFor('broken', self::wrapped($onCall)));
        self::assertStringNotContainsString('/var/www', ToolFailure::toldFor('broken', self::wrapped($onCall)));
        self::assertStringNotContainsString('Repository', ToolFailure::toldFor('broken', self::wrapped($inside)));
    }

    public function testAMissingRightAndAnUnreachableServiceAreToldPlainly(): void
    {
        self::assertStringContainsString('pas le droit', ToolFailure::toldFor('broken', self::wrapped(new AccessDeniedException('voter X'))));
        $unreachable = ToolFailure::toldFor('broken', self::wrapped(new TransportException('Could not resolve host: api.interne')));
        self::assertStringContainsString('n\'a pas pu joindre', $unreachable);
        self::assertStringNotContainsString('api.interne', $unreachable);
    }

    private static function wrapped(\Throwable $cause): \Throwable
    {
        return ToolExecutionException::executionFailed(new ToolCall('c1', 'broken', []), $cause);
    }

    public function testEveryFailureSentenceIsRecognisedAndAnOrdinaryResultIsNot(): void
    {
        foreach ([new \RuntimeException('panne'), new RecordNotFound('La fiche 4 n\'existe pas.')] as $failure) {
            self::assertTrue(ToolFailure::told(ToolFailure::toldFor('look_up', $failure)));
        }

        self::assertFalse(ToolFailure::told('Fiche de Paul'));
        self::assertFalse(ToolFailure::told('L\'outil « agenda » a trouvé trois rendez-vous.'));
    }
}
