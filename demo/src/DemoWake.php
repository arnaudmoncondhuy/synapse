<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Demo;

use ArnaudMoncondhuy\Synapse\Initiative;
use ArnaudMoncondhuy\Synapse\Purpose;
use ArnaudMoncondhuy\Synapse\Wake;

/**
 * Le réveil du matin de la démo : chaque jour dès sept heures, l'assistant regarde les dossiers
 * ouverts, et écrit quand l'un d'eux attend. Ce qu'il dit se lit sur la page de ses réveils.
 */
final class DemoWake implements Wake
{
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
        return 'Tu suis les dossiers de dépannage de la personne. Ce qui mérite d\'être dit : un dossier qui attend une action d\'elle, ou une échéance proche.';
    }

    public function brief(string $account, \DateTimeImmutable $now): string
    {
        return \sprintf("Nous sommes le %s.\nDossiers ouverts :\n- 14 : panne d'imprimante chez Mme Martin, ouvert le 2 décembre ; la pièce est arrivée le 9, le rendez-vous de pose n'est pas pris.", $now->format('d/m/Y'));
    }

    public function deliver(string $account, string $text, Initiative $initiative): void
    {
    }
}
