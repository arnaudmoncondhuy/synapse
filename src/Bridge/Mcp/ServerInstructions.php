<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Mcp;

use ArnaudMoncondhuy\Synapse\Protections;
use ArnaudMoncondhuy\Synapse\Safeguards;
use ArnaudMoncondhuy\Synapse\ServerWording;
use Mcp\Server\Builder;

/**
 * Les consignes que lit un agent en se connectant au serveur MCP : le texte de l'application,
 * puis la liste des fiches de méthode avec ce qui dit quand les ouvrir, la précision de
 * l'application, puis les protections, telles que les réglages les laissent. Les mots que l'application remplace
 * ({@see ServerWording}) le sont dans son texte comme dans la liste.
 *
 * L'application fait passer la fabrique de son serveur par {@see fit()}.
 */
final readonly class ServerInstructions
{
    public const string GUIDES = 'Des fiches de méthode disent quels outils prendre, dans quel ordre, et ce qu\'il ne faut pas faire. Au début d\'une demande, ouvrir avec « read_guide » la fiche qui correspond, puis la suivre :';

    /**
     * @param (\Closure(): array<string, string>)|null $guides les fiches, par nom, avec la ligne qui dit quand les ouvrir
     */
    public function __construct(
        private string $own,
        private string $safeguards,
        private ?\Closure $guides = null,
        private ?ServerWording $wording = null,
        private ?Protections $protections = null,
    ) {
    }

    public function text(): string
    {
        $index = null === $this->guides ? [] : ($this->guides)();
        $words = $this->wording?->words() ?? [];
        $parts = [trim(strtr($this->own, $words))];

        if ([] !== $index) {
            $parts[] = self::GUIDES."\n".implode("\n", array_map(static fn (string $name, string $when): string => \sprintf('- `%s` : %s', $name, strtr($when, $words)), array_keys($index), $index));
        }

        $parts[] = trim($this->wording?->addendum() ?? '');

        return Safeguards::onto(implode("\n\n", array_filter($parts, static fn (string $part): bool => '' !== $part)), $this->safeguards, $this->protections);
    }

    public function fit(Builder $builder): Builder
    {
        return $builder->setInstructions($this->text());
    }
}
