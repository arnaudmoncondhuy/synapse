<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit;

use ArnaudMoncondhuy\Synapse\Agent\Speaker;
use ArnaudMoncondhuy\Synapse\CallPatience;
use ArnaudMoncondhuy\Synapse\CallRecord;
use ArnaudMoncondhuy\Synapse\Conversation\MessageCodec;
use ArnaudMoncondhuy\Synapse\Editing\SettingsSchema;
use ArnaudMoncondhuy\Synapse\Gateway\Ceilings;
use ArnaudMoncondhuy\Synapse\Gateway\Gateway;
use ArnaudMoncondhuy\Synapse\ModelUnavailable;
use ArnaudMoncondhuy\Synapse\Purpose;
use ArnaudMoncondhuy\Synapse\Role;
use ArnaudMoncondhuy\Synapse\Safeguards;
use ArnaudMoncondhuy\Synapse\SettingsVersion;
use ArnaudMoncondhuy\Synapse\Speakable;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryCallLog;
use ArnaudMoncondhuy\Synapse\Testing\InMemorySettingsStore;
use ArnaudMoncondhuy\Synapse\VoiceLine;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\ModelCatalog\FallbackModelCatalog;
use Symfony\AI\Platform\ModelRouter\CatalogBasedModelRouter;
use Symfony\AI\Platform\Platform;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Provider;
use Symfony\AI\Platform\Result\BinaryResult;
use Symfony\AI\Platform\Test\MockModelClient;
use Symfony\AI\Platform\Test\MockResultConverter;
use Symfony\AI\Platform\TokenUsage\TokenUsage;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;

/**
 * La voix : ce qui se prononce, la phrase écrite pour être dite, et la lecture par un modèle qui
 * parle.
 */
final class VoiceTest extends TestCase
{
    public function testNothingThatCannotBeSpokenIsReadAloud(): void
    {
        self::assertSame("Le dossier est classé.\nIl reste les pièces.\nVoir la fiche.", Speakable::of("**Le dossier** est _classé_.\n\n- Il reste `pieces.yaml` les pièces.\n## [Voir la fiche](https://exemple.fr/fiche).\n"), 'ni emphase, ni puce, ni titre, ni code, ni adresse');
        self::assertSame('Un mot-clé, une incise — ici.', Speakable::of('Un mot-clé, une incise — ici.'), 'un tiret dans la phrase reste');
    }

    public function testTheSpokenSentenceIsToldApartAndNeverStaysInTheThread(): void
    {
        $answer = "<voix>Oui, c'est classé.</voix>\n\nLe dossier **D-12** est classé.";

        self::assertSame("Oui, c'est classé.", VoiceLine::of($answer));
        self::assertSame('Le dossier **D-12** est classé.', VoiceLine::removedFrom($answer));
        self::assertSame('Le dossier **D-12** est classé.', MessageCodec::encode(Message::ofAssistant($answer))[1]['text'] ?? null, 'le fil relu au tour suivant ne la reprend pas');
        self::assertNull(VoiceLine::of('<voix>coupée sans fin'));
        self::assertSame('coupée sans fin', VoiceLine::removedFrom('<voix>coupée sans fin'), 'une balise restée ouverte laisse son texte');
    }

    public function testASpeakerReadsAloudWithTheVoiceOfItsModelAndIsCountedUnderItsPurpose(): void
    {
        $client = new MockModelClient(static function (): BinaryResult {
            return new BinaryResult(str_repeat("\0\0", 100), 'audio/L16;codec=pcm;rate=16000');
        });
        $platform = new Platform([new Provider('mock', [$client], [new MockResultConverter()], new FallbackModelCatalog())], new CatalogBasedModelRouter());
        $store = new InMemorySettingsStore();
        $price = [['since' => '2026-01-01', 'currency' => 'USD', 'input' => 1.0, 'output' => 10.0]];
        $store->add(new SettingsVersion('v1', new \DateTimeImmutable(), 'test', null, SettingsSchema::normalize([
            'zones' => ['default' => 'any'],
            'roles' => ['standard' => ['model' => 'm'], 'voice' => ['model' => 'tts']],
            'models' => [
                'm' => ['platform' => 'mock', 'family' => 'gemini', 'prices' => $price],
                'tts' => ['platform' => 'mock', 'family' => 'gemini', 'voice' => 'Sulafat', 'prices' => $price],
            ],
        ])));
        $log = new InMemoryCallLog();
        $clock = new MockClock('2026-12-18 10:00:00');
        $gateway = new Gateway($store, new ServiceLocator(['mock' => static fn (): PlatformInterface => $platform]), new Ceilings($log, $clock), $log, $clock);

        $sound = new Speaker($gateway, SpeakingPurpose::Voice)->say('**Bonjour** '.str_repeat('a', 500));

        self::assertNotNull($sound);
        self::assertStringStartsWith('RIFF', $sound, 'un son brut devient un fichier WAV que le navigateur joue');
        self::assertSame(16000, unpack('V', substr($sound, 24, 4))[1] ?? null, 'au débit que dit son type');
        $options = $client->getCalls()[0]['options'];
        self::assertSame(['AUDIO'], $options['generationConfig']['responseModalities']);
        self::assertSame('Sulafat', $options['generationConfig']['speechConfig']['voiceConfig']['prebuiltVoiceConfig']['voiceName']);
        self::assertStringNotContainsString('**', (string) json_encode($client->getCalls()[0]['payload']));
        self::assertStringNotContainsString(str_repeat('a', 400), (string) json_encode($client->getCalls()[0]['payload']), 'le texte se coupe à 400 caractères');
        self::assertSame(['speaking.voice'], array_map(static fn (CallRecord $record): string => $record->purpose, $log->records()));
        self::assertSame(Role::Voice, $log->records()[0]->role);
        self::assertNull(new Speaker($gateway, SpeakingPurpose::Voice)->say('**  **'), 'rien à dire : aucun appel');
        self::assertNull(new Speaker($gateway, SpeakingPurpose::Voice)->say(str_repeat('*', 5_000).'Trop loin.'), 'un texte démesuré ne se lit que par son début');
        self::assertCount(1, $client->getCalls());
    }

    public function testTheDoctorTriesAModelThatSpeaksByAskingASound(): void
    {
        $client = new MockModelClient(static fn (): BinaryResult => new BinaryResult(str_repeat("\0\0", 100), 'audio/L16;codec=pcm;rate=24000'));
        $platform = new Platform([new Provider('mock', [$client], [new MockResultConverter()], new FallbackModelCatalog())], new CatalogBasedModelRouter());
        $store = new InMemorySettingsStore();
        $store->add(new SettingsVersion('v1', new \DateTimeImmutable(), 'test', null, SettingsSchema::normalize([
            'zones' => ['default' => 'any'],
            'roles' => ['voice' => ['model' => 'tts']],
            'models' => ['tts' => ['model' => 'gemini-3.8-flash-tts', 'platform' => 'mock', 'family' => 'gemini', 'voice' => 'Sulafat', 'prices' => [['since' => '2026-01-01', 'currency' => 'USD', 'input' => 1.0, 'output' => 10.0]]]],
        ])));
        $log = new InMemoryCallLog();
        $clock = new MockClock('2026-12-21 10:00:00');
        $gateway = new Gateway($store, new ServiceLocator(['mock' => static fn (): PlatformInterface => $platform]), new Ceilings($log, $clock), $log, $clock);

        self::assertNull($gateway->probe('tts'));
        self::assertSame(['AUDIO'], $client->getCalls()[0]['options']['generationConfig']['responseModalities'] ?? null);
        self::assertSame('synapse:doctor', $log->records()[0]->purpose);
    }

    public function testASpeakerSaysWhichModelSpokeAndWhatItCountedWaitsLittleAndTriesOnceMore(): void
    {
        $patience = new CallPatience();
        $waited = [];
        $failures = 1;
        $client = new MockModelClient(static function () use ($patience, &$waited, &$failures): BinaryResult {
            $waited[] = $patience->seconds();

            if ($failures-- > 0) {
                throw new RuntimeException('Unexpected response code 503: "…"');
            }

            $sound = new BinaryResult(str_repeat("\0\0", 100), 'audio/L16;codec=pcm;rate=24000');
            $sound->getMetadata()->add('token_usage', new TokenUsage(promptTokens: 12, completionTokens: 340));

            return $sound;
        });
        $platform = new Platform([new Provider('mock', [$client], [new MockResultConverter()], new FallbackModelCatalog())], new CatalogBasedModelRouter());
        $store = new InMemorySettingsStore();
        $price = [['since' => '2026-01-01', 'currency' => 'USD', 'input' => 1.0, 'output' => 10.0]];
        $store->add(new SettingsVersion('v1', new \DateTimeImmutable(), 'test', null, SettingsSchema::normalize([
            'zones' => ['default' => 'any'],
            'roles' => ['voice' => ['model' => 'tts']],
            'models' => ['tts' => ['model' => 'gemini-3.8-flash-tts', 'platform' => 'mock', 'family' => 'gemini', 'voice' => 'Sulafat', 'prices' => $price]],
        ])));
        $log = new InMemoryCallLog();
        $clock = new MockClock('2026-12-21 10:00:00');
        $gateway = new Gateway($store, new ServiceLocator(['mock' => static fn (): PlatformInterface => $platform]), new Ceilings($log, $clock), $log, $clock);

        $speech = new Speaker($gateway, SpeakingPurpose::Voice, $patience)->speak('Bonjour à tous.');

        self::assertNotNull($speech);
        self::assertStringStartsWith('RIFF', $speech->sound);
        self::assertSame('gemini-3.8-flash-tts', $speech->model, 'le modèle qui a parlé, sous le nom de son fournisseur');
        self::assertSame([12, 340], [$speech->inputTokens, $speech->outputTokens]);
        self::assertSame([Speaker::PATIENCE, Speaker::PATIENCE], $waited, 'chaque essai attend peu');
        self::assertNull($patience->seconds(), 'hors de la voix, les délais restent ceux du client');
        self::assertCount(2, $log->records(), 'l\'essai manqué et le nouvel essai se comptent au journal');
        self::assertSame([12, 340], [$log->records()[1]->usage()->input, $log->records()[1]->usage()->output]);

        $failures = 2;
        self::assertInstanceOf(ModelUnavailable::class, (static function () use ($gateway, $patience): ?\Throwable {
            try {
                new Speaker($gateway, SpeakingPurpose::Voice, $patience)->speak('Encore.');
            } catch (\Throwable $failure) {
                return $failure;
            }

            return null;
        })(), 'un seul nouvel essai');
    }

    public function testATextReadAloudLeavesAloneWithoutInstructionNorSafeguardsWhichAModelThatSpeaksRefuses(): void
    {
        $client = new MockModelClient(static fn (): BinaryResult => new BinaryResult(str_repeat("\0\0", 100), 'audio/L16;codec=pcm;rate=16000'));
        $platform = new Platform([new Provider('mock', [$client], [new MockResultConverter()], new FallbackModelCatalog())], new CatalogBasedModelRouter());
        $store = new InMemorySettingsStore();
        $price = [['since' => '2026-01-01', 'currency' => 'USD', 'input' => 1.0, 'output' => 10.0]];
        $store->add(new SettingsVersion('v1', new \DateTimeImmutable(), 'test', null, SettingsSchema::normalize([
            'zones' => ['default' => 'any'],
            'roles' => ['voice' => ['model' => 'tts']],
            'models' => ['tts' => ['platform' => 'mock', 'family' => 'gemini', 'voice' => 'Sulafat', 'prices' => $price]],
        ])));
        $log = new InMemoryCallLog();
        $clock = new MockClock('2026-12-18 10:00:00');
        $gateway = new Gateway($store, new ServiceLocator(['mock' => static fn (): PlatformInterface => $platform]), new Ceilings($log, $clock), $log, $clock);

        new Speaker($gateway, SpeakingPurpose::Voice)->say('Bonjour à tous.');

        $payload = (string) json_encode($client->getCalls()[0]['payload'], \JSON_UNESCAPED_UNICODE);
        self::assertStringContainsString('Bonjour à tous.', $payload);
        self::assertStringNotContainsString(mb_substr(Safeguards::BLOCK, 0, 40), $payload);
        self::assertStringNotContainsString('system', $payload);
    }
}

enum SpeakingPurpose: string implements Purpose
{
    case Voice = 'speaking.voice';

    public function role(): Role
    {
        return Role::Voice;
    }
}
