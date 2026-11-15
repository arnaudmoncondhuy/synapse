<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Doctrine;

use Doctrine\ORM\Tools\Event\GenerateSchemaEventArgs;

/**
 * Fait connaître les tables du moteur au schéma de l'application.
 *
 * Sans cela, la comparaison de schéma de Doctrine les prendrait pour des tables oubliées et
 * proposerait de les supprimer. Avec, la migration qui les crée se génère comme les autres.
 */
final readonly class SchemaListener
{
    public function __construct(
        private DbalThreadStore $store,
        private DbalNoteStore $notes,
    ) {
    }

    public function postGenerateSchema(GenerateSchemaEventArgs $event): void
    {
        $event->setSchema($this->notes->configureSchema($this->store->configureSchema($event->getSchema())));
    }
}
