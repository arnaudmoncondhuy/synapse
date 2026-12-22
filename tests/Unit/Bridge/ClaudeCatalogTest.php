<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit\Bridge;

use ArnaudMoncondhuy\Synapse\Bridge\Anthropic\ClaudeCatalog;
use ArnaudMoncondhuy\Synapse\Bridge\Anthropic\OpenClaudeCatalogPass;
use ArnaudMoncondhuy\Synapse\Editing\KnownModels;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\Anthropic\Claude;
use Symfony\AI\Platform\Bridge\Anthropic\ModelCatalog;
use Symfony\AI\Platform\Capability;
use Symfony\AI\Platform\Exception\ModelNotFoundException;
use Symfony\AI\Platform\ModelCatalog\ModelCatalogInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

final class ClaudeCatalogTest extends TestCase
{
    public function testEveryClaudeOfTheCatalogueIsServedEvenBeforeSymfonyAiKnowsIt(): void
    {
        foreach (KnownModels::all() as $known) {
            if ('claude' === $known->family) {
                self::assertInstanceOf(Claude::class, new ClaudeCatalog()->getModel($known->id), $known->id);
            }
        }

        $opus = new ClaudeCatalog()->getModel('claude-opus-5-6');
        self::assertTrue($opus->supports(Capability::OUTPUT_STRUCTURED));
        self::assertTrue($opus->supports(Capability::TOOL_CALLING));

        $this->expectException(ModelNotFoundException::class);
        new ClaudeCatalog()->getModel('gemini-3.8-flash');
    }

    public function testThePlatformOfTheSymfonyBundleIsOpenedWithoutAnySetting(): void
    {
        $container = new ContainerBuilder();
        $container->register(OpenClaudeCatalogPass::CATALOG, ModelCatalog::class)->setPublic(true);
        $container->addCompilerPass(new OpenClaudeCatalogPass());
        $container->compile();
        $catalog = $container->get(OpenClaudeCatalogPass::CATALOG);

        self::assertInstanceOf(ModelCatalogInterface::class, $catalog);
        self::assertSame('claude-sonnet-5-6', $catalog->getModel('claude-sonnet-5-6')->getName());
    }
}
