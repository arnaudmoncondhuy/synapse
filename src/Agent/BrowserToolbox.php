<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Agent;

use ArnaudMoncondhuy\Synapse\Protection;
use ArnaudMoncondhuy\Synapse\Protections;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Agent\Toolbox\ToolResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Tool\Tool;

/**
 * Les outils de l'application, sans celui qui fait lire une page quand l'adresse du navigateur est
 * vide. Quand il est là, il dit au modèle les mots que sa question peut porter d'après les réglages
 * ({@see Protection::PrivateSearch}).
 */
final readonly class BrowserToolbox implements ToolboxInterface
{
    public function __construct(
        private ToolboxInterface $inner,
        private WebBrowser $browser,
        private Protections $protections,
    ) {
    }

    public function getTools(): array
    {
        $tools = [];

        foreach ($this->inner->getTools() as $tool) {
            if (WebBrowser::TOOL !== $tool->getName()) {
                $tools[] = $tool;
            } elseif ($this->browser->placed()) {
                $tools[] = $this->protections->active(Protection::PrivateSearch) ? $tool : new Tool($tool->getReference(), $tool->getName(), str_replace(WebResearch::PUBLIC_WORDS, WebResearch::PRIVATE_WORDS, $tool->getDescription()), $tool->getParameters(), $tool->getMetadata());
            }
        }

        return $tools;
    }

    public function execute(ToolCall $toolCall): ToolResult
    {
        return $this->inner->execute($toolCall);
    }
}
