<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit;

use ArnaudMoncondhuy\Synapse\Editing\FallbackGaps;
use ArnaudMoncondhuy\Synapse\Editing\SettingsSchema;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\AbleTestPurpose;
use PHPUnit\Framework\TestCase;

/**
 * Un modèle de secours qui ne sait pas faire ce que fait le modèle qu'il remplace, ou ce dont une
 * tâche de son préréglage a besoin, se signale ; un modèle hors du catalogue ne se juge pas.
 */
final class FallbackGapsTest extends TestCase
{
    public function testAFallbackThatCannotDoWhatTheMainModelOrATaskOfItsPresetNeedsIsSaid(): void
    {
        $price = [['since' => '2026-01-01', 'currency' => 'USD', 'input' => 1.0, 'output' => 1.0]];
        $document = SettingsSchema::normalize([
            'roles' => [
                'light' => ['model' => 'flash', 'fallbacks' => ['inconnu']],
                'standard' => ['model' => 'flash', 'fallbacks' => ['haiku']],
            ],
            'presets' => [
                'econome' => ['label' => 'Économe', 'model' => 'haiku', 'fallbacks' => ['flash']],
            ],
            'models' => [
                'flash' => ['model' => 'gemini-3.8-flash', 'platform' => 'p', 'family' => 'gemini', 'prices' => $price],
                'haiku' => ['model' => 'claude-haiku-4-5', 'platform' => 'p', 'family' => 'claude', 'prices' => $price],
                'inconnu' => ['model' => 'modele-hors-catalogue', 'platform' => 'p', 'family' => 'openai', 'prices' => $price],
            ],
        ]);

        self::assertSame([
            'Le modèle de secours « haiku » du préréglage « standard » n\'écoute pas l\'audio, ce que fait « flash » ; ne regarde pas la vidéo, ce que fait « flash ».',
        ], FallbackGaps::warnings($document, AbleTestPurpose::class), 'un secours qui sait tout, ou hors du catalogue, ne se signale pas');
        self::assertSame(['haiku'], array_keys(FallbackGaps::of($document, AbleTestPurpose::class)['standard']));
    }

    public function testATaskNeedTheMainModelLacksTooIsSaidOfTheFallback(): void
    {
        $price = [['since' => '2026-01-01', 'currency' => 'USD', 'input' => 1.0, 'output' => 1.0]];
        $document = SettingsSchema::normalize([
            'roles' => [
                'light' => ['model' => 'inconnu'],
                'standard' => ['model' => 'inconnu', 'fallbacks' => ['haiku']],
            ],
            'models' => [
                'haiku' => ['model' => 'claude-haiku-4-5', 'platform' => 'p', 'family' => 'claude', 'prices' => $price],
                'inconnu' => ['model' => 'modele-hors-catalogue', 'platform' => 'p', 'family' => 'openai', 'prices' => $price],
            ],
        ]);

        self::assertSame([
            'Le modèle de secours « haiku » du préréglage « standard » n\'écoute pas l\'audio, dont la tâche « listen » a besoin.',
        ], FallbackGaps::warnings($document, AbleTestPurpose::class));
    }
}
