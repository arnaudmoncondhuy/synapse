<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit;

use ArnaudMoncondhuy\Synapse\Editing\KnownModel;
use ArnaudMoncondhuy\Synapse\Editing\KnownModels;
use ArnaudMoncondhuy\Synapse\Editing\SettingsSchema;
use PHPUnit\Framework\TestCase;

final class KnownModelsTest extends TestCase
{
    public function testEveryKnownModelHasAUniqueNameAPositivePriceAndADatedPriceListInOrder(): void
    {
        $ids = array_map(static fn (KnownModel $model): string => $model->id, KnownModels::all());

        self::assertSame($ids, array_values(array_unique($ids)), 'un nom ne figure qu\'une fois');

        foreach (KnownModels::all() as $model) {
            self::assertContains($model->kind, [KnownModel::TEXT, KnownModel::IMAGE, KnownModel::VOICE, KnownModel::EMBEDDING], $model->id);
            $since = array_column($model->prices, 'since');
            $sorted = $since;
            sort($sorted);
            self::assertSame($sorted, $since, $model->id.' : les prix se suivent par date');

            foreach ($model->prices as $price) {
                self::assertGreaterThan(0, $price['input'], $model->id);
                if (KnownModel::EMBEDDING !== $model->kind) {
                    self::assertGreaterThan(0, $price['output'], $model->id.' : seul un modèle d\'empreintes n\'écrit rien');
                }
            }
        }
    }

    public function testTheShortLabelOfAModelIsItsNameWithoutItsFamilyNorItsVersion(): void
    {
        $short = static fn (string $id): ?string => KnownModels::find($id)?->shortLabel();

        self::assertSame('Haiku', $short('claude-haiku-5-5'));
        self::assertSame('Sonnet', $short('claude-sonnet-5-5'));
        self::assertSame('Flash-Lite', $short('gemini-3.5-flash-lite'));
        self::assertSame('Pro', $short('gemini-3.1-pro-preview'));
        self::assertSame('Nano Banana', $short('gemini-nano-banana-3'));

        foreach (KnownModels::all() as $model) {
            self::assertNotSame('', $model->shortLabel(), $model->id);
        }
    }

    public function testEveryClaudeModelSaysHowItTurnsItsThinkingDownAndSonnetFivePointFiveRefusesDisabled(): void
    {
        $forms = [KnownModel::THINKING_DISABLED, KnownModel::THINKING_BETWEEN_TOOLS, KnownModel::THINKING_ALWAYS, KnownModel::THINKING_BUDGET];

        foreach (KnownModels::all() as $model) {
            self::assertSame('claude' === $model->family, \in_array($model->thinking, $forms, true), $model->id);
        }

        self::assertSame(KnownModel::THINKING_BETWEEN_TOOLS, KnownModels::find('claude-sonnet-5-5')?->thinking);
        self::assertSame(KnownModel::THINKING_ALWAYS, KnownModels::find('claude-opus-5-5')?->thinking);
        self::assertSame(KnownModel::THINKING_BUDGET, KnownModels::find('claude-haiku-4-5')?->thinking);
    }

    public function testOpusAndSonnetFivePointSixAlwaysThinkAndCostWhatTheProviderSays(): void
    {
        foreach (['claude-opus-5-6' => [4.0, 20.0, 0.20], 'claude-sonnet-5-6' => [2.0, 10.0, 0.10]] as $id => [$input, $output, $read]) {
            $model = KnownModels::find($id);

            self::assertSame(KnownModel::THINKING_ALWAYS, $model?->thinking, $id);
            self::assertTrue(KnownModels::alwaysThinks($id));
            self::assertSame(1000000, $model->context);
            self::assertSame([$input, $output, $read], [$model->prices[0]['input'], $model->prices[0]['output'], $model->prices[0]['cache_read'] ?? null]);
            self::assertSame($input * 1.25, SettingsSchema::normalize(['currency' => 'USD', 'roles' => array_fill_keys(['light', 'standard', 'strong'], ['model' => 'm']), 'models' => ['m' => $model->entry('p')]])['models']['m']['prices'][0]['cache_write'], $id.' : ce qui s\'écrit au cache');
        }

        self::assertFalse(KnownModels::alwaysThinks('claude-sonnet-5-5'));
        self::assertNotNull(KnownModels::find('claude-sonnet-5-5'), 'les modèles d\'avant restent');
    }

    public function testTheEmbeddingModelOfGeminiCostsWhatTheVertexAiPricePageSays(): void
    {
        $model = KnownModels::find('gemini-embedding-2');

        self::assertSame(KnownModel::EMBEDDING, $model?->kind);
        self::assertSame(0.20, $model->prices[0]['input']);
        self::assertSame(0.0, $model->prices[0]['output']);
        self::assertSame(3072, $model->dimensions);
        self::assertSame('google', $model->maker);
    }

    public function testTheEntryForTheSettingsCarriesTheModelNameThePlatformTheFamilyAndTheUsdPrices(): void
    {
        $entry = KnownModels::find('claude-haiku-5-5')?->entry('app.anthropic');

        self::assertSame('claude-haiku-5-5', $entry['model'] ?? null);
        self::assertSame('app.anthropic', $entry['platform'] ?? null);
        self::assertSame('claude', $entry['family'] ?? null);
        self::assertSame('USD', $entry['prices'][0]['currency'] ?? null);
        self::assertSame(0.10, $entry['prices'][0]['input'] ?? null);
        self::assertArrayNotHasKey('voice', $entry);
        self::assertSame('Sulafat', KnownModels::find('gemini-3.8-flash-tts')?->entry('p')['voice'] ?? null, 'un modèle de voix a une voix');
        self::assertNull(KnownModels::find('modele-inconnu'));
    }

    public function testTheAbilitiesOfAModelAreKnownWordsAndAnEmptyListMeansWeDoNotKnow(): void
    {
        foreach (KnownModels::all() as $model) {
            foreach ($model->abilities as $ability) {
                self::assertArrayHasKey($ability, KnownModel::ABILITIES, $model->id);
            }
        }

        self::assertContains('lit les images', KnownModels::find('claude-haiku-5-5')?->abilityLabels() ?? []);
        self::assertSame([], KnownModels::find('gemini-3.8-flash-tts')?->abilityLabels(), 'un modèle dont on ignore les compétences n\'en affiche aucune');
        self::assertSame(['image', 'pdf', 'audio', 'video', 'tools', 'thinking', 'structured'], array_keys(KnownModels::find('gemini-4-carbon')?->abilityLabels() ?? []));
        self::assertArrayNotHasKey('video', KnownModels::find('claude-fable-5-2')?->abilityLabels() ?? [], 'aucun modèle Claude ne regarde la vidéo');
    }

    public function testNoPromotionIsCountedInTheListAndTheFullPriceIsKept(): void
    {
        foreach (['gemini-3.8-flash', 'gemini-3.7-flash', 'gemini-3.6-flash'] as $id) {
            $prices = KnownModels::find($id)->prices ?? [];

            self::assertCount(1, $prices, $id);
            self::assertSame(1.5, $prices[0]['input'], $id);
            self::assertSame(7.5, $prices[0]['output'], $id);
        }
    }

    public function testARetirementAnnouncedByTheProviderTravelsWithTheModelIntoTheSettings(): void
    {
        $model = KnownModels::find('claude-opus-4-5');

        self::assertNotNull($model);
        self::assertSame('2027-01-22', $model->retires);
        self::assertSame('2027-01-22', $model->entry('platform')['retires'] ?? null);
        self::assertArrayNotHasKey('retires', KnownModels::find('claude-opus-5-5')?->entry('platform') ?? []);
    }
}
