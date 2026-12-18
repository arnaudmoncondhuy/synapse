<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Une page que le fournisseur a trouvée en cherchant sur internet pour une réponse : son adresse,
 * et son titre en texte simple.
 *
 * Seule une adresse sûre devient une source : une page web, `https` ou `http`, sur un nom d'hôte
 * public, sans identifiants. Une adresse qui lancerait du code, viserait la machine elle-même ou
 * un réseau privé, n'est jamais montrée.
 */
final readonly class WebSource
{
    /** Le plus de sources montrées sous une réponse. */
    public const int SHOWN = 8;

    public const int TITLE_LENGTH = 160;

    public const int URL_LENGTH = 2000;

    private function __construct(
        public string $url,
        public string $title,
    ) {
    }

    public static function safe(string $url, string $title = ''): ?self
    {
        $url = trim($url);

        if ('' === $url || \strlen($url) > self::URL_LENGTH || preg_match('/[\s\x00-\x1f]/', $url)) {
            return null;
        }

        $parts = parse_url($url);

        if (false === $parts || !\in_array(mb_strtolower($parts['scheme'] ?? ''), ['https', 'http'], true) || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        $host = mb_strtolower(trim($parts['host'] ?? '', '[]'));

        if ('' === $host || 'localhost' === $host || str_ends_with($host, '.localhost') || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
            return null;
        }

        if (false !== filter_var($host, \FILTER_VALIDATE_IP) && false === filter_var($host, \FILTER_VALIDATE_IP, \FILTER_FLAG_NO_PRIV_RANGE | \FILTER_FLAG_NO_RES_RANGE)) {
            return null;
        }

        if (false === filter_var($host, \FILTER_VALIDATE_IP) && !str_contains($host, '.')) {
            return null;
        }

        $title = trim((string) preg_replace('/\s+/u', ' ', strip_tags(html_entity_decode($title, \ENT_QUOTES | \ENT_HTML5))));

        return new self($url, mb_substr('' === $title ? $host : $title, 0, self::TITLE_LENGTH));
    }

    /**
     * Des sources sans double, dans l'ordre où elles sont venues, au plus {@see SHOWN}.
     *
     * @param list<self> $sources
     *
     * @return list<self>
     */
    public static function distinct(array $sources): array
    {
        $kept = [];

        foreach ($sources as $source) {
            $kept[$source->url] ??= $source;
        }

        return \array_slice(array_values($kept), 0, self::SHOWN);
    }

    /**
     * @return array{url: string, title: string}
     */
    public function toArray(): array
    {
        return ['url' => $this->url, 'title' => $this->title];
    }

    /**
     * Une source rangée, relue : nulle quand elle n'est plus sûre.
     */
    public static function fromArray(mixed $kept): ?self
    {
        return \is_array($kept) && \is_string($kept['url'] ?? null) ? self::safe($kept['url'], \is_string($kept['title'] ?? null) ? $kept['title'] : '') : null;
    }
}
