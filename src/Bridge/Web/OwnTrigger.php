<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Web;

use ArnaudMoncondhuy\Synapse\Bridge\Console\RunTasksCommand;
use ArnaudMoncondhuy\Synapse\Bridge\Messenger\AnswerInBackground;
use ArnaudMoncondhuy\Synapse\Memory\GatewayMemoryEmbeddings;
use ArnaudMoncondhuy\Synapse\TriggerKind;

/**
 * Ce que le paquet lance lui-même dans toute application qui l'installe, sous le nom que le journal
 * garde comme origine : ses pages, ses commandes, son message et sa recherche dans la mémoire.
 *
 * C'est la part du paquet dans les déclarations que lit la carte des tâches ; l'application déclare
 * la sienne ({@see \ArnaudMoncondhuy\Synapse\TaskList}). Une page, une commande ou un message du
 * paquet qui appelle l'IA a sa ligne ici.
 */
enum OwnTrigger: string
{
    case ChatSend = 'synapse_chat_send';

    case ChatDecide = 'synapse_chat_decide';

    case ChatRetry = 'synapse_chat_retry';

    case ChatSpeech = 'synapse_chat_speech';

    case ApiSend = 'synapse_api_send';

    case ApiDecide = 'synapse_api_decide';

    case ApiRetry = 'synapse_api_retry';

    case ApiVoice = 'synapse_api_voice';

    case ApiSpeak = 'synapse_api_speak';

    case Background = AnswerInBackground::class;

    case MemorySearch = GatewayMemoryEmbeddings::SEARCH_ORIGIN;

    case Wakes = 'synapse:wake';

    case Tasks = RunTasksCommand::NAME;

    case Bench = 'synapse:bench';

    /**
     * Ce qui le lance, en une phrase ; ce qui précède la première virgule est son titre sur la carte.
     */
    public function sentence(): string
    {
        return match ($this) {
            self::ChatSend => 'quand la personne écrit à l\'assistant, dans la fenêtre de discussion',
            self::ChatDecide => 'quand un accord est donné ou refusé, sous un geste que l\'assistant propose',
            self::ChatRetry => 'quand la personne relance une réponse, par « Réessayer »',
            self::ChatSpeech => 'quand une réponse se lit à voix haute, dans la fenêtre de discussion',
            self::ApiSend => 'quand l\'appli envoie un message, celle du téléphone ou une autre, par l\'API',
            self::ApiDecide => 'quand l\'appli donne ou refuse un accord, par l\'API',
            self::ApiRetry => 'quand l\'appli relance une réponse, par l\'API',
            self::ApiVoice => 'quand l\'appli fait écouter une réponse, par l\'API, la première fois : le son se garde ensuite',
            self::ApiSpeak => 'quand l\'appli fait lire un texte, par l\'API',
            self::Background => 'quand une réponse se fait en fond, dans un worker, après un message envoyé',
            self::MemorySearch => 'à chaque recherche dans la mémoire, pour chercher par le sens',
            self::Wakes => 'au passage des réveils, que la crontab lance',
            self::Tasks => 'à l\'heure de ce qui est programmé, par l\'assistant ou par l\'application',
            self::Bench => 'quand un banc d\'essai se joue, à la main',
        };
    }

    public function kind(): TriggerKind
    {
        return match ($this) {
            self::Wakes, self::Tasks => TriggerKind::Clock,
            default => TriggerKind::Event,
        };
    }

    /**
     * Si l'assistant y répond dans une discussion. Une tâche qui déclare l'une de ces réponses les
     * sert toutes : écrire, donner un accord, relancer, par la fenêtre, par l'API ou en fond.
     */
    public function answers(): bool
    {
        return match ($this) {
            self::ChatSend, self::ChatDecide, self::ChatRetry, self::ApiSend, self::ApiDecide, self::ApiRetry, self::Background => true,
            default => false,
        };
    }

    /**
     * Si les outils de l'application y travaillent : une autre de ses tâches peut alors en partir, et
     * c'est à elle de le déclarer. Ailleurs, le paquet est seul à appeler l'IA.
     */
    public function runsTools(): bool
    {
        return $this->answers() || self::Wakes === $this || self::Tasks === $this;
    }
}
