<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Web;

use ArnaudMoncondhuy\Synapse\Feature;
use ArnaudMoncondhuy\Synapse\FeatureMode;
use ArnaudMoncondhuy\Synapse\Protection;
use ArnaudMoncondhuy\Synapse\PurposeNames;

/**
 * Le nom qu'une personne lit pour un réglage du document, d'après son chemin, et sa valeur en mots.
 * Un réglage qu'il ne connaît pas n'a pas de nom : son chemin le dit.
 */
final readonly class SettingWords
{
    private const array ROOT = [
        'currency' => 'Monnaie des limites',
        'rounds' => 'Allers-retours avec les outils, par réponse',
        'zones.default' => 'Où les données sont traitées',
        'ceilings.daily' => 'Limite de dépense par jour',
        'ceilings.answer' => 'Limite de dépense par réponse',
        'ceilings.person_hourly' => 'Appels au modèle, par personne et par heure',
        'ceilings.mcp_per_minute' => 'Appels d\'outils par MCP, par personne et par minute',
        'ceilings.accounts.daily' => 'Limite de dépense d\'une personne, par jour',
        'ceilings.accounts.monthly' => 'Limite de dépense d\'une personne, par mois',
        'ceilings.reserve.amount' => 'Réserve : montant gardé',
        'set_aside.after' => 'Échecs de suite avant de mettre un modèle de côté',
    ];

    /** Ce que règle un préréglage, une tâche ou un étage. */
    private const array CHOICE = [
        'label' => 'nom',
        'role' => 'préréglage',
        'preset' => 'préréglage',
        'model' => 'modèle',
        'fallbacks' => 'modèle de secours',
        'thinking' => 'effort de réflexion',
        'rounds' => 'allers-retours avec les outils',
        'searches' => 'recherches sur internet par réponse',
        'answer' => 'limite de dépense par réponse',
        'quick' => 'passage rapide',
        'quick_tools' => 'outils pendant le passage rapide',
    ];

    private const array QUOTA_RETRY = [
        'times' => 'nouveaux essais quand le quota est atteint',
        'seconds' => 'pause avant un nouvel essai, en secondes',
        'longest' => 'attente au plus, en secondes',
    ];

    private const array MODEL = [
        'model' => 'nom chez le fournisseur',
        'platform' => 'service qui le sert',
        'family' => 'famille',
        'region' => 'région',
        'voice' => 'voix',
        'retires' => 'date de retrait',
    ];

    private const array PRICE = [
        'since' => 'premier jour',
        'currency' => 'monnaie',
        'input' => 'envoi',
        'cache_read' => 'envoi déjà gardé en mémoire',
        'cache_write' => 'mise en mémoire',
        'output' => 'réponse',
        'thinking' => 'réflexion',
        'search' => 'mille recherches sur internet',
    ];

    /**
     * @param array<string, string> $tools       le nom lisible des outils, par nom technique
     * @param array<string, string> $protections celui des protections de l'application, par leur nom
     */
    public function __construct(
        private PurposeNames $names,
        private array $tools = [],
        private array $protections = [],
    ) {
    }

    /**
     * @param list<string> $path les clés du document, de la racine au réglage
     */
    public function name(array $path): ?string
    {
        [$first, $second, $third, $fourth] = $path + [null, null, null, null];

        return self::ROOT[implode('.', $path)] ?? match (true) {
            null === $second => null,
            'exchange_rates' === $first => \sprintf('Taux de change : %s', $second),
            'roles' === $first => self::named(ucfirst(AdminScreen::ROLES[$second] ?? $second), self::choice(\array_slice($path, 2))),
            'presets' === $first => self::named(\sprintf('Préréglage « %s »', $second), self::choice(\array_slice($path, 2))),
            'paces' === $first => self::named(\sprintf('Allure « %s »', $second), self::choice(\array_slice($path, 2))),
            'models' === $first && 'prices' === $third => self::named(\sprintf('Modèle « %s »', $second), self::nth('prix', $fourth, self::PRICE[$path[4] ?? ''] ?? null)),
            'models' === $first => self::named(\sprintf('Modèle « %s »', $second), self::MODEL[$third ?? ''] ?? null),
            'zones' === $first && null !== $third => self::named($this->task($third), 'où ses données sont traitées'),
            'features' === $first => null === ($feature = Feature::tryFrom($second)) ? null : \sprintf('Option « %s »', $feature->label()),
            'tools' === $first => \sprintf('Outil « %s »', $this->tools[$second] ?? $second),
            'protections' === $first => \sprintf('Protection « %s »', Protection::tryFrom($second)?->label() ?? $this->protections[$second] ?? $second),
            'set_aside' === $first && null !== $third => self::nth('Pause d\'un modèle mis de côté, en minutes', $third),
            'ceilings' === $first => $this->ceiling([$second, ...\array_slice($path, 2)]),
            'purposes' === $first && 'stages' === $third && null !== $fourth => self::named(\sprintf('%s, étage « %s »', $this->task($second), $this->names->stage($second, $fourth)), self::choice(\array_slice($path, 4))),
            'purposes' === $first && 'quota_retry' === $third => self::named($this->task($second), self::QUOTA_RETRY[$fourth ?? ''] ?? null),
            'purposes' === $first => self::named($this->task($second), self::choice(\array_slice($path, 2))),
            default => null,
        };
    }

    /**
     * La valeur d'un réglage telle qu'elle se lit : un choix en mots, un nombre à la française, le
     * reste tel quel.
     *
     * @param list<string> $path
     */
    public function value(array $path, mixed $value): string
    {
        $key = $path[\count($path) - 1] ?? '';

        return match (true) {
            \is_bool($value) => $value ? 'oui' : 'non',
            \is_int($value), \is_float($value) => str_replace('.', ',', (string) json_encode($value, \JSON_PRESERVE_ZERO_FRACTION)),
            !\is_string($value) => json_encode($value, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE) ?: '…',
            'thinking' === $key => AdminScreen::THINKING[$value] ?? $value,
            'quick' === $key, 'role' === $key => AdminScreen::SHORT_ROLES[$value] ?? $value,
            'region' === $key => AdminScreen::regionLabel($value) ?? $value,
            'zones' === $path[0] => ['eu' => 'en Europe', 'any' => 'partout dans le monde'][$value] ?? $value,
            'features' === $path[0] => mb_strtolower(FeatureMode::tryFrom($value)?->label() ?? $value),
            'tools' === $path[0] => ['on' => 'proposé', 'off' => 'désactivé'][$value] ?? $value,
            'protections' === $path[0] => ['on' => 'active', 'off' => 'coupée'][$value] ?? $value,
            default => $value,
        };
    }

    /**
     * @param non-empty-list<string> $path sous « ceilings »
     */
    private function ceiling(array $path): ?string
    {
        [$first, $second, $third] = $path + [null, null, null];

        return match (true) {
            null === $second => null,
            'purposes' === $first => self::named($this->task($second), 'limite de dépense par jour'),
            'accounts' === $first && null !== $third => self::named($this->task($third), 'limite de dépense d\'une personne, par jour'),
            'reserve' === $first && 'purposes' === $second => 'Réserve : tâche qui y a droit',
            'reserve' === $first && null !== $third => \sprintf('Réserve : étage qui y a droit, %s', lcfirst($this->task($third))),
            'gestures' === $first => self::named(\sprintf('Geste « %s »', $this->tools[$second] ?? $second), ['max' => 'nombre de fois par personne', 'hours' => 'sur combien d\'heures'][$third ?? ''] ?? null),
            default => null,
        };
    }

    /**
     * @param array<int, string> $path sous un préréglage, une tâche ou un étage
     */
    private static function choice(array $path): ?string
    {
        $word = self::CHOICE[$path[0] ?? ''] ?? null;

        return null === $word || !isset($path[1]) ? $word : self::nth($word, $path[1]);
    }

    private function task(string $purpose): string
    {
        return \sprintf('Tâche « %s »', $this->names->name($purpose));
    }

    private static function named(string $of, ?string $what): ?string
    {
        return null === $what ? null : $of.' : '.$what;
    }

    /**
     * Un élément d'une liste, numéroté à partir du deuxième.
     */
    private static function nth(string $word, ?string $index, ?string $detail = ''): ?string
    {
        if (null === $detail) {
            return null;
        }

        return $word.(null === $index || '0' === $index ? '' : ' n° '.((int) $index + 1)).('' === $detail ? '' : ', '.$detail);
    }
}
