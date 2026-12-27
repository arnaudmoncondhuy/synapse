<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Demo;

use ArnaudMoncondhuy\Synapse\Brief;
use ArnaudMoncondhuy\Synapse\Capability;
use ArnaudMoncondhuy\Synapse\ChatOpening;
use ArnaudMoncondhuy\Synapse\ChatOpenings;
use ArnaudMoncondhuy\Synapse\ChatSetup;
use ArnaudMoncondhuy\Synapse\Conversation;
use ArnaudMoncondhuy\Synapse\Purpose;
use ArnaudMoncondhuy\Synapse\ToolPlaces;

/**
 * Le réparateur de l'atelier, seul compte de la démonstration. Sur la fiche d'une réparation,
 * l'assistant en parle et peut la classer ; ailleurs, il parcourt l'atelier, cherche des
 * créneaux et confie les devis à son aide. Il peut chercher sur internet partout.
 */
final readonly class DemoSetup implements ChatSetup, ChatOpenings
{
    public function __construct(
        private ToolPlaces $places,
        private Brief $brief,
    ) {
    }

    public function openings(?string $subject): array
    {
        return !self::onRepair($subject)
            ? [
                new ChatOpening('Le point du jour', 'Quelles réparations attendent quelque chose de moi ?'),
                new ChatOpening('Un créneau', 'Trouve-moi un créneau d\'une heure et demie cette semaine pour poser le joint chez Mme Martin, le matin.'),
                new ChatOpening('Un devis', 'Prépare le devis de la réparation R-2026-033.'),
                new ChatOpening('Un calcul', 'Calcule ma recette du trimestre, avec un graphique.'),
                new ChatOpening('Une page web', 'Lis https://fr.wikipedia.org/wiki/Lave-linge et dis-moi ce qu\'est un lave-linge.'),
                new ChatOpening('Une pièce', 'Cherche sur internet le prix d\'un joint de hublot pour un lave-linge Bosch Serie 6.'),
            ]
            : [new ChatOpening('Résumer', 'Résume cette réparation en trois lignes.'), new ChatOpening('Classer', 'Classe cette réparation, elle est terminée.')];
    }

    public function abilities(?string $subject): array
    {
        return !self::onRepair($subject)
            ? ['Parcourir les réparations en cours et lire leurs fiches', 'Trouver un créneau libre dans l\'agenda de l\'atelier', 'Faire préparer un devis par son aide', 'Calculer en Python, et dessiner un graphique', 'Ouvrir une page web et vous dire ce qu\'elle affiche', 'Chercher une pièce ou une notice sur internet, sources à l\'appui', 'Retenir vos préférences pour la suite']
            : ['Lire et résumer cette réparation', 'La classer, avec votre accord', 'Chercher une pièce sur internet'];
    }

    public function account(): string
    {
        return 'demo';
    }

    public function allows(?string $subject): bool
    {
        return true;
    }

    public function purpose(?string $subject): Purpose
    {
        return DemoPurpose::Chat;
    }

    public function instructions(Conversation $conversation): string
    {
        $subject = $conversation->subject ?? '';
        $here = self::onRepair($subject) ? \sprintf(' La conversation porte sur la réparation %s.', substr($subject, 8)) : '';

        return $this->brief->part('Consigne de l\'assistant', 'Tu es l\'assistant de '.Workshop::NAME.', un réparateur d\'électroménager du pays de Bray. Tu aides le réparateur à suivre ses réparations, ses rendez-vous et ses devis. Réponds court et concret, en français. Quand on te demande un geste, comme classer une réparation, appelle son outil sans redemander : l\'écran demande lui-même l\'accord de la personne.'.$here);
    }

    public function capabilities(Conversation $conversation): array
    {
        return [Capability::WebSearch];
    }

    public function tools(Conversation $conversation): ?array
    {
        return $this->places->in(self::onRepair($conversation->subject) ? 'dossier' : 'atelier');
    }

    private static function onRepair(?string $subject): bool
    {
        return null !== $subject && str_starts_with($subject, 'dossier:');
    }
}
