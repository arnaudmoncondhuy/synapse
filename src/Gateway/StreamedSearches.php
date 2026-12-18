<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Gateway;

use Symfony\AI\Platform\Event\ResultEvent;
use Symfony\AI\Platform\Result\DeferredResult;

/**
 * Pose un relevé des recherches sur internet sous chaque réponse en flux qui peut en faire :
 * Gemini ne les nomme que dans les morceaux du flux, que le convertisseur ne garde pas, et les
 * pages trouvées, par Gemini comme par Claude, n'arrivent que là.
 *
 * Il passe avant tout autre écouteur du résultat, pour que ceux-ci reçoivent déjà la réponse
 * relevée. Une réponse entière, ou un flux sans recherche demandée, reste telle quelle.
 */
final class StreamedSearches
{
    public const int PRIORITY = 1024;

    public function __invoke(ResultEvent $event): void
    {
        $options = $event->getOptions();

        if (true !== ($options['stream'] ?? false) || (true !== ($options['server_tools']['google_search'] ?? false) && true !== ($options['server_tools']['web_search'] ?? false))) {
            return;
        }

        $deferred = $event->getDeferredResult();

        if ($deferred->getRawResult() instanceof SearchTally) {
            return;
        }

        $event->setDeferredResult(new DeferredResult($deferred->getResultConverter(), new SearchTally($deferred->getRawResult()), $options));
    }
}
