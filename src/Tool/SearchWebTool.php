<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tool;

use ArnaudMoncondhuy\Synapse\Agent\Labeled;
use ArnaudMoncondhuy\Synapse\Agent\LeavesNoTrace;
use ArnaudMoncondhuy\Synapse\Agent\NeedsFeature;
use ArnaudMoncondhuy\Synapse\Agent\OutsideText;
use ArnaudMoncondhuy\Synapse\Agent\RunScope;
use ArnaudMoncondhuy\Synapse\Agent\WebResearch;
use ArnaudMoncondhuy\Synapse\CallContext;
use ArnaudMoncondhuy\Synapse\CeilingReached;
use ArnaudMoncondhuy\Synapse\Feature;
use ArnaudMoncondhuy\Synapse\Protection;
use ArnaudMoncondhuy\Synapse\Protections;
use ArnaudMoncondhuy\Synapse\Purpose;
use ArnaudMoncondhuy\Synapse\ToolPermission;
use ArnaudMoncondhuy\Synapse\WebSource;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;
use Symfony\AI\Platform\Tool\ToolEffectHints;

/**
 * Demande une recherche sur internet pendant une réponse : seuls la question et les mots à chercher
 * partent, par un appel à part ({@see WebResearch}), jamais le fil ni ce que la réponse sait de la
 * personne. Une recherche dont les mots ne peuvent pas partir est refusée, et le modèle lit pourquoi.
 */
#[ToolPermission(ToolPermission::ANYONE)]
#[AsTool(WebResearch::TOOL, 'Cherche sur internet une information publique (un tarif, un horaire, une démarche, une actualité, une définition) et rend ce que disent les pages, avec leurs adresses. `question` : ce qu\'il faut trouver, en une phrase ; `query` : les mots à donner au moteur. Seuls ces deux textes partent : '.WebResearch::PUBLIC_WORDS, effectHints: new ToolEffectHints(readOnlyHint: true, destructiveHint: false, openWorldHint: true))]
final readonly class SearchWebTool implements LeavesNoTrace, Labeled, NeedsFeature
{
    public static function label(): string
    {
        return 'Chercher sur internet';
    }

    public static function feature(): Feature
    {
        return Feature::WebSearch;
    }

    public function __construct(
        private WebResearch $research,
        private Purpose $purpose,
        private RunScope $scope,
        private LoggerInterface $logger = new NullLogger(),
        private ?Protections $protections = null,
    ) {
    }

    /**
     * @param string $question ce qu'il faut trouver, en une phrase
     * @param string $query    les mots à donner au moteur
     */
    public function __invoke(string $question, string $query): OutsideText|string
    {
        try {
            $finding = $this->research->find($this->purpose, $question, $query, $this->scope->context() ?? new CallContext());
        } catch (CeilingReached) {
            return 'La recherche sur internet n\'est pas partie : un plafond de dépense est atteint. Réponds sans.';
        } catch (\Throwable $failure) {
            $this->logger->warning('Une recherche sur internet a échoué : {error}.', ['error' => $failure::class]);

            return 'La recherche sur internet a échoué. Réponds sans, et dis-le simplement à la personne.';
        }

        if ($finding->isRefused()) {
            return 'Recherche refusée : '.$finding->refusal.($this->protections?->active(Protection::PrivateSearch) ?? true ? ' Reformule-la avec des mots publics seulement, ou réponds sans.' : ' Reformule-la sans cela, ou réponds sans.');
        }

        if (!$finding->found()) {
            return 'Les pages trouvées ne répondent pas clairement. Ne devine pas.';
        }

        return new OutsideText(
            $finding->summary."\n\n".implode("\n", array_map(static fn (WebSource $source): string => '- '.$source->title.' : '.$source->url, $finding->sources)),
            'Voici ce que disent les pages trouvées sur internet.',
        );
    }
}
