<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit\Bridge;

use ArnaudMoncondhuy\Synapse\Bridge\Messenger\AnswerInBackground;
use ArnaudMoncondhuy\Synapse\Bridge\Web\OwnTrigger;
use ArnaudMoncondhuy\Synapse\Memory\GatewayMemoryEmbeddings;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Routing\Loader\PhpFileLoader;

final class OwnTriggerTest extends TestCase
{
    /** Les pages et les commandes du paquet qui n'appellent pas l'IA, ou seulement pour l'essai des modèles. */
    private const array WITHOUT_AI = [
        'synapse_chat', 'synapse_chat_usage', 'synapse_chat_features', 'synapse_chat_memory', 'synapse_chat_memory_write',
        'synapse_chat_memory_forget', 'synapse_chat_initiatives', 'synapse_chat_task_stop', 'synapse_chat_thread',
        'synapse_chat_list', 'synapse_chat_threads', 'synapse_chat_trash_many', 'synapse_chat_restore_many',
        'synapse_chat_stop', 'synapse_chat_rename', 'synapse_chat_file', 'synapse_chat_export', 'synapse_chat_trash',
        'synapse_api_settings', 'synapse_api_threads', 'synapse_api_main', 'synapse_api_thread', 'synapse_api_remove',
        'synapse_api_stop', 'synapse_api_rename', 'synapse_api_trash', 'synapse_api_restore', 'synapse_api_forget',
        'synapse_api_file',
        'synapse:settings:import', 'synapse:settings:export', 'synapse:memories:to-facts', 'synapse:report',
        'synapse:conversations:reindex', 'synapse:conversations:encrypt', 'synapse:guides:skill', 'synapse:doctor', 'synapse:declaration:check',
        'synapse:traces:purge',
    ];

    public function testEachPageCommandAndMessageOfTheBundleIsATriggerOrSaidWithoutAi(): void
    {
        $root = \dirname(__DIR__, 3);
        $loader = new PhpFileLoader(new FileLocator($root.'/config/routes'));
        $found = [AnswerInBackground::class, GatewayMemoryEmbeddings::SEARCH_ORIGIN];

        foreach (['chat.php', 'api.php'] as $file) {
            $found = [...$found, ...array_keys($loader->load($file)->all())];
        }

        foreach (glob($root.'/src/Bridge/Console/*Command.php') ?: [] as $file) {
            /** @var class-string $class */
            $class = 'ArnaudMoncondhuy\\Synapse\\Bridge\\Console\\'.basename($file, '.php');
            $attribute = new \ReflectionClass($class)->getAttributes(AsCommand::class)[0] ?? null;
            self::assertNotNull($attribute, $class.' porte son nom de commande');
            $found[] = (string) $attribute->newInstance()->name;
        }

        $known = [...array_column(OwnTrigger::cases(), 'value'), ...self::WITHOUT_AI];
        sort($found);
        sort($known);

        self::assertSame($found, $known, 'une page ou une commande nouvelle se déclare dans OwnTrigger, ou se dit sans IA ici');
    }

    public function testEachSentenceOpensWithATitleThatFitsTheMap(): void
    {
        foreach (OwnTrigger::cases() as $trigger) {
            $title = (string) preg_replace('/\s*[,(:;].*$/u', '', $trigger->sentence());

            self::assertLessThanOrEqual(40, mb_strlen($title), $title);
            self::assertDoesNotMatchRegularExpression('/route|POST|synapse|_/i', $title, 'le moment se dit avec les mots de la personne');
        }
    }
}
