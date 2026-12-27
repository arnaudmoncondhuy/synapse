<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Editing;

use ArnaudMoncondhuy\Synapse\Currency;
use ArnaudMoncondhuy\Synapse\DataZone;
use ArnaudMoncondhuy\Synapse\Family;
use ArnaudMoncondhuy\Synapse\Feature;
use ArnaudMoncondhuy\Synapse\FeatureMode;
use ArnaudMoncondhuy\Synapse\Protection;
use ArnaudMoncondhuy\Synapse\QuotaRetry;
use ArnaudMoncondhuy\Synapse\Role;
use ArnaudMoncondhuy\Synapse\Settings;
use ArnaudMoncondhuy\Synapse\Thinking;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\NodeInterface;
use Symfony\Component\Config\Definition\Processor;

/**
 * La forme d'un document de réglages : ce qu'il peut dire, et ce qu'il doit dire.
 */
final class SettingsSchema
{
    /** Le plus grand montant d'un plafond, dans la monnaie des plafonds. */
    private const float MOST = 1_000_000_000.0;

    /**
     * Le document, complété de ses valeurs par défaut.
     *
     * @param array<string, mixed> $raw
     *
     * @return array<string, mixed>
     *
     * @throws InvalidConfigurationException quand il ne respecte pas sa forme
     */
    public static function normalize(array $raw): array
    {
        /* @var array<string, mixed> */
        return new Processor()->process(self::tree(), [$raw]);
    }

    /**
     * Le document sans ce qu'il n'a pas besoin de dire : les protections actives, avec la clé
     * `protections` quand elle n'en coupe aucune, et les options `run_code` et `browse_web` quand elles sont
     * toujours activées.
     *
     * @param array<array-key, mixed> $document
     *
     * @return array<array-key, mixed>
     */
    public static function withoutImpliedDefaults(array $document): array
    {
        if (\is_array($document['protections'] ?? null)) {
            $document['protections'] = array_filter($document['protections'], static fn (mixed $mode): bool => FeatureMode::On->value !== $mode);

            if ([] === $document['protections']) {
                unset($document['protections']);
            }
        }

        foreach ([Feature::RunCode->value, Feature::BrowseWeb->value] as $option) {
            if (\is_array($document['features'] ?? null) && FeatureMode::On->value === ($document['features'][$option] ?? null)) {
                unset($document['features'][$option]);
            }
        }

        return $document;
    }

    private static function tree(): NodeInterface
    {
        $currencies = array_map(static fn (Currency $currency): string => $currency->value, Currency::cases());
        $levels = array_map(static fn (Thinking $level): string => $level->value, Thinking::cases());
        $families = array_map(static fn (Family $family): string => $family->value, Family::cases());
        $zones = array_map(static fn (DataZone $zone): string => $zone->value, DataZone::cases());
        $modes = array_map(static fn (FeatureMode $mode): string => $mode->value, FeatureMode::cases());
        $roleNames = array_map(static fn (Role $role): string => $role->value, Role::cases());

        $builder = new TreeBuilder('settings');
        $root = $builder->getRootNode()->children();

        $root
            ->enumNode('currency')
                ->info('La monnaie des plafonds et de l\'affichage. Les coûts restent écrits dans la monnaie de leur facture.')
                ->values($currencies)
                ->defaultValue(Currency::Usd->value)
            ->end()
            ->arrayNode('exchange_rates')
                ->info('Pour chaque autre monnaie de facture, ce que vaut une unité dans la monnaie des plafonds.')
                ->useAttributeAsKey('currency')
                ->normalizeKeys(false)
                ->floatPrototype()->min(0.000001)->end()
            ->end();

        $roles = $root->arrayNode('roles')
            ->info('Les préréglages de départ — rapide, courant, puissant — et l\'image, la voix, les empreintes : quel modèle tient chacun, et combien il réfléchit.')
            ->children();

        foreach (Role::cases() as $role) {
            $roles
                ->arrayNode($role->value)
                    ->children()
                        ->scalarNode('model')->info('Le nom du modèle, déclaré sous models.')->isRequired()->cannotBeEmpty()->end()
                        ->arrayNode('fallbacks')
                            ->info('Les modèles essayés ensuite, dans l\'ordre, quand le fournisseur ne peut pas servir le précédent : modèle introuvable ou retiré, quota atteint, panne. Une réponse refusée ou une demande mal formée n\'en essaie aucun.')
                            ->scalarPrototype()->cannotBeEmpty()->end()
                        ->end()
                        ->enumNode('thinking')->info('Combien le modèle réfléchit avant de répondre. Nul : le réglage du fournisseur.')->values([...$levels, null])->defaultNull()->end()
                    ->end()
                ->end();
        }

        $roles->end()->end();

        $root
            ->arrayNode('presets')
                ->info('Les préréglages de texte que l\'application ajoute à ceux de départ (light, standard, strong), sous le nom qu\'elle choisit : un nom lisible, un modèle, ses secours et sa réflexion. Une tâche ou un étage les nomme (preset).')
                ->useAttributeAsKey('name')
                ->normalizeKeys(false)
                ->arrayPrototype()
                    ->children()
                        ->scalarNode('label')->info('Ce qu\'on lit à l\'écran : « Rapide, chez Google ».')->isRequired()->cannotBeEmpty()->end()
                        ->scalarNode('model')->info('Le nom du modèle, déclaré sous models.')->isRequired()->cannotBeEmpty()->end()
                        ->arrayNode('fallbacks')
                            ->info('Les modèles essayés ensuite, dans l\'ordre, quand le fournisseur ne peut pas servir le précédent.')
                            ->scalarPrototype()->cannotBeEmpty()->end()
                        ->end()
                        ->enumNode('thinking')->info('Combien le modèle réfléchit avant de répondre. Nul : le réglage du fournisseur.')->values([...$levels, null])->defaultNull()->end()
                    ->end()
                ->end()
            ->end();

        $root
            ->arrayNode('models')
                ->info('Les modèles que les rôles peuvent nommer.')
                ->useAttributeAsKey('name')
                ->normalizeKeys(false)
                ->arrayPrototype()
                    ->children()
                        ->scalarNode('model')->info('Le nom du modèle chez le fournisseur, quand il n\'est pas celui des réglages : un même modèle servi depuis deux régions y a deux noms.')->defaultNull()->end()
                        ->scalarNode('platform')->info('L\'identifiant du service de la plateforme Symfony AI qui sert ce modèle.')->isRequired()->cannotBeEmpty()->end()
                        ->enumNode('family')->info('La famille du modèle, qui dit comment il compte et comment il entend la réflexion.')->values($families)->isRequired()->end()
                        ->scalarNode('region')->info('La région qui le sert : « eu », « europe-west4 », « global »… Une plateforme régionale l\'appelle là ; pour une autre, elle doit dire celle que sa plateforme sert. Elle décide de la zone des données, et du tarif : Google facture « global » et les autres régions à deux prix.')->defaultNull()->end()
                        ->scalarNode('voice')->info('La voix d\'un modèle qui parle, sous le nom que lui donne son fournisseur : « Sulafat »… Nul : celle du fournisseur.')->defaultNull()->end()
                        ->scalarNode('retires')->info('Le jour où le fournisseur retire ce modèle, en AAAA-MM-JJ, s\'il est annoncé. Dès ce jour, ses replis le remplacent.')->defaultNull()->end()
                        ->arrayNode('prices')
                            ->info('Ses prix successifs, au plein tarif, par million de tokens. Pour un modèle du catalogue, ils peuvent s\'omettre quand son prix y est sûr.')
                            ->arrayPrototype()
                                ->children()
                                    ->scalarNode('since')->info('Le premier jour de ce prix, en AAAA-MM-JJ.')->isRequired()->end()
                                    ->enumNode('currency')->values($currencies)->isRequired()->end()
                                    ->floatNode('input')->min(0)->isRequired()->end()
                                    ->floatNode('cache_read')->min(0)->defaultValue(0.0)->end()
                                    ->floatNode('cache_write')->min(0)->defaultValue(0.0)->end()
                                    ->floatNode('output')->min(0)->isRequired()->end()
                                    ->floatNode('thinking')->info('Nul : la réflexion se paie au prix de la sortie.')->min(0)->defaultNull()->end()
                                    ->floatNode('search')->info('Pour mille recherches sur internet faites par le fournisseur.')->min(0)->defaultValue(0.0)->end()
                                ->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
            ->end()
            ->arrayNode('zones')
                ->info('Où les données de chaque usage ont le droit d\'être traitées.')
                ->addDefaultsIfNotSet()
                ->children()
                    ->enumNode('default')->info('Pour tout usage qui n\'est pas nommé dessous. « eu » : en Europe seulement ; « any » : partout.')->values($zones)->defaultValue(DataZone::Europe->value)->end()
                    ->arrayNode('purposes')
                        ->info('Pour un usage, par sa valeur.')
                        ->useAttributeAsKey('purpose')
                        ->normalizeKeys(false)
                        ->enumPrototype()->values($zones)->end()
                    ->end()
                ->end()
            ->end()
            ->integerNode('rounds')
                ->info('Combien d\'allers-retours d\'outils une réponse peut faire avant de devoir conclure.')
                ->min(1)
                ->defaultValue(Settings::DEFAULT_ROUNDS)
            ->end()
            ->arrayNode('ceilings')
                ->info('Les plafonds de dépense, dans la monnaie des plafonds.')
                ->addDefaultsIfNotSet()
                ->children()
                    ->floatNode('daily')->info('Pour tous les usages ensemble. Nul : pas de plafond.')->min(0)->max(self::MOST)->defaultNull()->end()
                    ->floatNode('answer')->info('Pour une réponse qui enchaîne plusieurs appels, tous ensemble ; revu entre deux allers-retours. Nul : pas de plafond.')->min(0)->max(self::MOST)->defaultNull()->end()
                    ->integerNode('person_hourly')->info('Le plus d\'appels au modèle qu\'une personne fait en une heure, toutes tâches confondues. Nul : pas de limite.')->min(1)->defaultNull()->end()
                    ->integerNode('mcp_per_minute')->info('Le plus d\'appels d\'outils qu\'un agent MCP fait en une minute, au nom d\'une personne. Nul : pas de limite.')->min(1)->defaultNull()->end()
                    ->arrayNode('purposes')
                        ->info('Pour un usage, par sa valeur.')
                        ->useAttributeAsKey('purpose')
                        ->normalizeKeys(false)
                        ->floatPrototype()->min(0)->max(self::MOST)->end()
                    ->end()
                    ->arrayNode('reserve')
                        ->info('Une part du plafond du jour gardée pour certains usages ou étages : les autres s\'arrêtent avant, eux peuvent aller jusqu\'au plafond. Sans plafond du jour, elle ne sert pas.')
                        ->canBeUnset()
                        ->children()
                            ->floatNode('amount')->info('La part gardée, dans la monnaie des plafonds.')->isRequired()->min(0)->max(self::MOST)->end()
                            ->arrayNode('purposes')
                                ->info('Les usages qui y ont droit, par leur valeur.')
                                ->scalarPrototype()->cannotBeEmpty()->end()
                            ->end()
                            ->arrayNode('stages')
                                ->info('Les étages qui y ont droit, par usage : la valeur de l\'usage, puis la liste de ses étages.')
                                ->useAttributeAsKey('purpose')
                                ->normalizeKeys(false)
                                ->arrayPrototype()->scalarPrototype()->cannotBeEmpty()->end()->end()
                            ->end()
                        ->end()
                    ->end()
                    ->arrayNode('accounts')
                        ->info('Les plafonds de chaque personne : ce qu\'une seule personne dépense au plus, en plus des plafonds de tous.')
                        ->canBeUnset()
                        ->children()
                            ->floatNode('daily')->info('Par jour, pour tous ses usages ensemble. Absent : pas de plafond.')->min(0)->max(self::MOST)->end()
                            ->floatNode('monthly')->info('Par mois, du 1er au dernier jour, pour tous ses usages ensemble. Absent : pas de plafond.')->min(0)->max(self::MOST)->end()
                            ->arrayNode('purposes')
                                ->info('Par jour, pour un usage, par sa valeur.')
                                ->useAttributeAsKey('purpose')
                                ->normalizeKeys(false)
                                ->floatPrototype()->min(0)->max(self::MOST)->end()
                            ->end()
                        ->end()
                    ->end()
                    ->floatNode('urgent')
                        ->info('Accepté pour les réglages qui le portent déjà ; aucun réveil ne le lit.')
                        ->min(0)
                    ->end()
                    ->arrayNode('gestures')
                        ->info('Combien de fois un geste se fait au plus, par personne, par son nom : le nom d\'un outil de l\'assistant, ou celui qu\'une application donne à un geste qu\'elle compte elle-même.')
                        ->useAttributeAsKey('gesture')
                        ->normalizeKeys(false)
                        ->arrayPrototype()
                            ->children()
                                ->integerNode('max')->info('Le plus de fois.')->isRequired()->min(0)->end()
                                ->integerNode('hours')->info('Sur tant d\'heures glissantes. Nul : sur le jour, à minuit dans le fuseau de l\'application.')->min(1)->defaultNull()->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
            ->end()
            ->arrayNode('purposes')
                ->info('Ce qu\'un usage règle autrement que son rôle, par sa valeur : un autre modèle, d\'autres allers-retours, un autre plafond par réponse. Ce qu\'il ne dit pas lui vient de son rôle et des réglages communs.')
                ->useAttributeAsKey('purpose')
                ->normalizeKeys(false)
                ->arrayPrototype()
                    ->children()
                        ->scalarNode('preset')->info('Le préréglage dont les modèles servent cet usage, à la place de celui que le code demande : un préréglage de l\'application, déclaré sous presets. Nul : celui du code.')->defaultNull()->end()
                        ->scalarNode('model')->info('Le modèle de cet usage, déclaré sous models, à la place de celui de son rôle. Nul : celui du rôle.')->defaultNull()->end()
                        ->arrayNode('fallbacks')
                            ->info('Les replis de ce modèle, dans l\'ordre. Seulement avec model.')
                            ->scalarPrototype()->cannotBeEmpty()->end()
                        ->end()
                        ->enumNode('thinking')->info('Combien le modèle réfléchit pour cet usage. Nul : comme son rôle, ou, avec model, le réglage du fournisseur.')->values([...$levels, null])->defaultNull()->end()
                        ->integerNode('rounds')->info('Les allers-retours d\'outils d\'une réponse de cet usage. Nul : le réglage commun.')->min(1)->defaultNull()->end()
                        ->integerNode('searches')->info('Combien de recherches sur internet une réponse de cet usage fait au plus, quand le fournisseur sait les compter (Claude). Nul : à son idée.')->min(1)->defaultNull()->end()
                        ->floatNode('answer')->info('Le plafond d\'une réponse de cet usage. Nul : le plafond commun.')->min(0)->max(self::MOST)->defaultNull()->end()
                        ->enumNode('quick')->info('Le rôle d\'un passage rapide : il répond d\'abord à ce qui se répond vite, et passe la main au modèle de l\'usage dès qu\'il faut un outil ou une vraie réflexion. Nul : pas de passage rapide.')->values([...$roleNames, null])->defaultNull()->end()
                        ->booleanNode('quick_tools')->info('Si le passage rapide peut se servir des outils de la réponse — noter, dater, cocher — avant de passer la main pour ce qui demande une recherche ou une vraie réflexion. Faux : il voit ces outils sans en exécuter aucun ; dès qu\'il en appelle un, le modèle de l\'usage répond à sa place.')->defaultFalse()->end()
                        ->arrayNode('quota_retry')
                            ->info('Quand le quota du fournisseur est atteint : attendre, puis redemander le même modèle avant de passer au modèle de secours, ou d\'échouer s\'il n\'y en a pas. Vaut pour tous les étages de l\'usage, jamais pour son passage rapide. Absent ou nul : aucun nouvel essai.')
                            ->treatNullLike(false)
                            ->canBeUnset()
                            ->children()
                                ->integerNode('times')->info('Combien de nouveaux essais d\'un même modèle, au plus.')->isRequired()->min(1)->max(5)->end()
                                ->floatNode('seconds')->info('La pause avant le premier nouvel essai, en secondes ; elle double à chaque essai, et s\'allonge si le fournisseur demande d\'attendre davantage.')->min(0.1)->max(60)->defaultValue(QuotaRetry::FIRST_PAUSE)->end()
                                ->floatNode('longest')->info('Combien de secondes l\'appel attend au plus, tous essais et tous modèles ensemble ; une pause qui dépasserait n\'est pas commencée. Nul : 5 quand une personne attend la réponse, 60 pour un travail de fond.')->min(0.1)->max(QuotaRetry::LONGEST)->defaultNull()->end()
                            ->end()
                        ->end()
                        ->arrayNode('stages')
                            ->info('Ce qu\'un étage de cet usage règle autrement que sa déclaration, par son nom. Ce qu\'il ne dit pas lui vient de ce que l\'application déclare pour lui.')
                            ->useAttributeAsKey('stage')
                            ->normalizeKeys(false)
                            ->arrayPrototype()
                                ->children()
                                    ->enumNode('role')->info('Le préréglage de départ dont le modèle sert cet étage. Nul : celui que l\'application déclare pour lui, sinon celui de l\'usage.')->values([...$roleNames, null])->defaultNull()->end()
                                    ->scalarNode('preset')->info('Le préréglage de l\'application dont le modèle sert cet étage, déclaré sous presets, à la place de son préréglage de départ. Nul : le préréglage de départ.')->defaultNull()->end()
                                    ->scalarNode('model')->info('Le modèle de cet étage, déclaré sous models, à la place de celui de son niveau. Nul : celui du niveau.')->defaultNull()->end()
                                    ->arrayNode('fallbacks')
                                        ->info('Les replis de ce modèle, dans l\'ordre. Seulement avec model.')
                                        ->scalarPrototype()->cannotBeEmpty()->end()
                                    ->end()
                                    ->enumNode('thinking')->info('Combien le modèle réfléchit à cet étage. Nul : ce que l\'application déclare pour lui, sinon comme son modèle.')->values([...$levels, null])->defaultNull()->end()
                                ->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
            ->end();

        $root
            ->arrayNode('paces')
                ->info('Les allures que chaque personne choisit pour un fil, dans l\'ordre où elles se proposent ; la première sert un fil neuf. Chacune nomme un rôle, jamais un modèle, et remplace pour ce fil le rôle de l\'usage ; la zone des données de l\'usage reste la même. Moins de deux allures : rien à choisir.')
                ->useAttributeAsKey('key')
                ->normalizeKeys(false)
                ->arrayPrototype()
                    ->children()
                        ->scalarNode('label')->info('Ce que la personne lit : « Rapide », « Précise ».')->isRequired()->cannotBeEmpty()->end()
                        ->enumNode('role')->info('Le rôle dont le modèle répond à cette allure.')->values($roleNames)->isRequired()->end()
                        ->enumNode('quick')->info('Le rôle d\'un passage rapide pour cette allure, comme sous purposes. Nul : pas de passage rapide.')->values([...$roleNames, null])->defaultNull()->end()
                        ->booleanNode('quick_tools')->info('Si le passage rapide de cette allure peut se servir des outils, comme sous purposes.')->defaultFalse()->end()
                    ->end()
                ->end()
            ->end();

        $root
            ->arrayNode('set_aside')
                ->info('La mise de côté d\'un modèle qui échoue de suite par la faute de son fournisseur (accès refusé, quota, panne, injoignable, introuvable) : la porte passe à ses secours le temps d\'une pause, qui s\'allonge à chaque nouvel échec ; à la fin, un seul appel le réessaie, et une réussite efface le compte.')
                ->addDefaultsIfNotSet()
                ->children()
                    ->integerNode('after')->info('Combien d\'échecs de suite le mettent de côté.')->min(1)->defaultValue(3)->end()
                    ->arrayNode('minutes')
                        ->info('La durée de chaque pause, en minutes : la première, puis celle après un nouvel échec, et ainsi de suite ; la dernière vaut pour toutes les suivantes.')
                        ->integerPrototype()->min(1)->end()
                        ->defaultValue([5, 15, 60, 240])
                    ->end()
                ->end()
            ->end();

        $features = $root->arrayNode('features')
            ->info('Les options qui peuvent se couper : « off », désactivée ; « on », toujours activée ; « choice », au choix de chaque personne, qui la garde tant qu\'elle ne l\'a pas coupée.')
            ->addDefaultsIfNotSet()
            ->children();

        foreach (Feature::cases() as $feature) {
            $features->enumNode($feature->value)->info($feature->label().'. '.$feature->description())->values($modes)->defaultValue(FeatureMode::On->value)->end();
        }

        $features->end()->end();

        $root
            ->arrayNode('tools')
                ->info('Les outils que l\'assistant peut employer, par nom : « off », coupé pour tout le monde ; « on », proposé. Un outil que ce réglage ne nomme pas est proposé.')
                ->useAttributeAsKey('name')
                ->normalizeKeys(false)
                ->enumPrototype()->values([FeatureMode::Off->value, FeatureMode::On->value])->end()
            ->end();

        $root
            ->arrayNode('protections')
                ->info('Les protections qui peuvent se couper, par nom : « off », coupée pour toute l\'application ; « on », active. Une protection que ce réglage ne nomme pas est active, et seules les protections coupées se gardent. Celles du paquet : '.implode(', ', array_map(static fn (Protection $protection): string => $protection->value, Protection::cases())).' ; s\'y ajoutent celles que l\'application déclare sous synapse.protections. Tout autre nom est refusé.')
                ->useAttributeAsKey('name')
                ->normalizeKeys(false)
                ->enumPrototype()->values([FeatureMode::Off->value, FeatureMode::On->value])->end()
            ->end();

        return $builder->buildTree();
    }
}
