<?php

declare(strict_types=1);

use ArnaudMoncondhuy\Synapse\Conversation\Chat;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryAnswerQueue;
use ArnaudMoncondhuy\Synapse\Tests\Kernel\SynapseTestKernel;

/*
 * Un processus qui écrit dans un fil, et répond à chacun de ses messages, pendant que d'autres font
 * de même : `php write-in-thread.php <base> <fil> <nom> <messages>`.
 */
require dirname(__DIR__, 2).'/vendor/autoload.php';

[, $database, $id, $name, $count] = array_map(strval(...), $_SERVER['argv']);
$kernel = new SynapseTestKernel(['answer_queue' => InMemoryAnswerQueue::class, 'chat' => ['while_answering' => true]], services: [InMemoryAnswerQueue::class => InMemoryAnswerQueue::class], database: $database);
$kernel->boot();
$chat = $kernel->getContainer()->get('test.chat');
assert($chat instanceof Chat);
$thread = $chat->find($id, 'compte-1') ?? throw new LogicException('Le fil manque.');

for ($i = 0; $i < (int) $count; ++$i) {
    $request = $chat->sayLater($thread, $name.' '.$i);
    $chat->working($request, 'Étape de '.$name);
    $chat->post($thread, 'Réponse à '.$name.' '.$i, during: $request);
    $chat->answered($request);
}
