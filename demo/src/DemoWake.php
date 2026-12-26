<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Demo;

use ArnaudMoncondhuy\Synapse\Brief;
use ArnaudMoncondhuy\Synapse\Initiative;
use ArnaudMoncondhuy\Synapse\Purpose;
use ArnaudMoncondhuy\Synapse\Wake;

/**
 * Le réveil du matin de l'atelier : chaque jour dès sept heures, l'assistant regarde les
 * réparations en cours, et écrit quand l'une d'elles attend. Ce qu'il dit se lit sur la page de
 * ses réveils.
 */
final readonly class DemoWake implements Wake
{
    public function __construct(
        private Brief $brief,
    ) {
    }

    public function name(): string
    {
        return 'matin';
    }

    public function purpose(): Purpose
    {
        return DemoPurpose::Chat;
    }

    public function accounts(): iterable
    {
        return ['demo'];
    }

    public function due(string $account, \DateTimeImmutable $now, ?\DateTimeImmutable $last): bool
    {
        $today = $now->setTime(7, 0);

        return $now >= $today && (null === $last || $last < $today);
    }

    public function instructions(): string
    {
        return $this->brief->part('Consigne du matin', 'Tu suis les réparations de '.Workshop::NAME.'. Ce qui mérite d\'être dit : une réparation qui attend une action du réparateur (une pose à planifier, une facture à envoyer, un devis à relancer), ou un rendez-vous proche.');
    }

    public function brief(string $account, \DateTimeImmutable $now): string
    {
        $lines = [];

        foreach (Workshop::REPAIRS as $reference => $repair) {
            $lines[] = \sprintf('- %s : %s, %s — %s. %s', $reference, $repair['appareil'], $repair['client'], $repair['etat'], str_replace("\n", ' ', $repair['fiche']));
        }

        return $this->brief->part('Les réparations en cours', \sprintf("Nous sommes le %s.\nRéparations en cours :\n%s", $now->format('d/m/Y'), implode("\n", $lines)), \count($lines));
    }

    public function deliver(string $account, string $text, Initiative $initiative): void
    {
    }
}
