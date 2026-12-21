<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Memory;

/**
 * Ce qu'une relecture des faits a décidé, tel que l'application l'a tiré de la réponse du
 * modèle : des réunions, des faits revus ou retirés (dans l'ordre du modèle), des faits neufs, et
 * des faits rangés. Rien n'en est appliqué sans passer les règles de {@see FactRevision}.
 */
final readonly class RevisionVerdict
{
    /**
     * @param list<MergeFacts>           $merges
     * @param list<ReviseFact|CloseFact> $changes
     * @param list<RetainFact>           $retains
     * @param list<FileFact>             $filings
     */
    public function __construct(
        public array $merges = [],
        public array $changes = [],
        public array $retains = [],
        public array $filings = [],
    ) {
    }
}
