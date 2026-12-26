<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Mcp\Client;

use ArnaudMoncondhuy\Synapse\AddedServerRefused;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Où une adresse donnée par une personne, ou par un serveur, a le droit de mener : en https, vers une
 * machine publique. L'application ouvre une liste précise d'adresses internes, chacune par son
 * origine entière (`http://192.168.1.20:8123`).
 *
 * L'adresse IP trouvée et vérifiée est celle où l'échange se connecte ensuite : le nom ne se
 * demande pas une seconde fois.
 *
 * @internal
 */
final readonly class AddressGuard
{
    private const int LENGTH = 2000;

    /** @var array<string, true> */
    private array $internal;

    /** @var \Closure(string): list<string> */
    private \Closure $resolve;

    /**
     * @param list<string>                          $internal les origines internes que l'application ouvre
     * @param (\Closure(string): list<string>)|null $resolve  les adresses IP d'un nom ; par défaut, celles du système
     */
    public function __construct(array $internal = [], ?\Closure $resolve = null)
    {
        $origins = [];

        foreach ($internal as $address) {
            if ('' === $address) {
                continue;
            }

            $parts = self::parts($address);

            if (null === $parts || !\in_array(rtrim($parts['path'], '/'), [''], true) || str_contains($address, '?')) {
                throw new \InvalidArgumentException(\sprintf('« %s » n\'ouvre rien : une adresse interne s\'écrit par son origine entière, « http://192.168.1.20:8123 ».', $address));
            }

            $origins[$parts['origin']] = true;
        }

        $this->internal = $origins;
        $this->resolve = $resolve ?? self::lookUp(...);
    }

    /**
     * Où se connecter pour cette adresse.
     *
     * @param bool $internal faux pour refuser aussi les adresses internes que l'application ouvre
     *
     * @return array{host: string, ip: string}
     *
     * @throws AddedServerRefused
     */
    public function check(string $url, bool $internal = true): array
    {
        $parts = self::parts($url);

        if (null === $parts) {
            throw new AddedServerRefused(AddedServerRefused::INVALID, 'Cette adresse n\'est pas une adresse web complète, comme « https://exemple.fr/mcp ».');
        }

        $opened = $internal && isset($this->internal[$parts['origin']]);

        if (!$opened && 'https' !== $parts['scheme']) {
            throw new AddedServerRefused(AddedServerRefused::ADDRESS, 'Cette adresse doit commencer par https://.');
        }

        $literal = filter_var(trim($parts['host'], '[]'), \FILTER_VALIDATE_IP);
        $found = false !== $literal ? [$literal] : ($this->resolve)($parts['host']);

        if ([] === $found) {
            throw new AddedServerRefused(AddedServerRefused::UNREACHABLE, 'Cette adresse ne mène nulle part : aucun serveur ne porte ce nom.');
        }

        foreach ($found as $ip) {
            if (!$opened && IpUtils::checkIp($ip, IpUtils::PRIVATE_SUBNETS)) {
                throw new AddedServerRefused(AddedServerRefused::ADDRESS, 'Cette adresse mène à un réseau interne : elle n\'est pas permise.');
            }
        }

        return ['host' => $parts['host'], 'ip' => $found[0]];
    }

    /**
     * Si cette adresse est une de celles que l'application ouvre sur son réseau.
     */
    public function opened(string $url): bool
    {
        return isset($this->internal[self::parts($url)['origin'] ?? '']);
    }

    /**
     * L'origine d'une adresse, sans son chemin ni ses paramètres, qui peuvent porter une clé : ce qui
     * se garde en clair et se montre. Vide pour ce qui n'est pas une adresse web.
     */
    public static function shown(string $url): string
    {
        return self::parts($url)['origin'] ?? '';
    }

    /**
     * L'adresse découpée ; nulle quand elle n'est pas une adresse web, qu'elle porte un nom et un mot
     * de passe, ou un caractère que deux lecteurs d'adresses comprendraient autrement.
     *
     * @return array{scheme: string, host: string, origin: string, path: string}|null
     */
    public static function parts(string $url): ?array
    {
        if (\strlen($url) > self::LENGTH || 1 !== preg_match('#^https?://[A-Za-z0-9\[][!-~]*$#i', $url) || 1 === preg_match('/[\\\\@\#"<>^`{|}]/', $url)) {
            return null;
        }

        $parts = parse_url($url);

        if (!\is_array($parts) || !isset($parts['host'], $parts['scheme'])) {
            return null;
        }

        $scheme = strtolower($parts['scheme']);
        $host = strtolower($parts['host']);

        if (1 !== preg_match('/^(\[[0-9a-f:.]+\]|[a-z0-9]([a-z0-9._-]*[a-z0-9])?)$/', $host)) {
            return null;
        }

        // « 0x7f.1 », « 127.1 » ou « 2130706433 » : un nombre, que certains lecteurs prennent pour une machine.
        if (false === filter_var(trim($host, '[]'), \FILTER_VALIDATE_IP) && 1 === preg_match('/(^|\.)(\d+|0x[0-9a-f]*)$/', $host)) {
            return null;
        }

        $port = $parts['port'] ?? null;
        $usual = 'https' === $scheme ? 443 : 80;

        return [
            'scheme' => $scheme,
            'host' => $host,
            'origin' => $scheme.'://'.$host.(null === $port || $usual === $port ? '' : ':'.$port),
            'path' => $parts['path'] ?? '/',
        ];
    }

    /**
     * @return list<string>
     */
    private static function lookUp(string $host): array
    {
        $found = gethostbynamel($host) ?: [];

        if (\defined('STREAM_PF_INET6')) {
            foreach (@dns_get_record($host, \DNS_AAAA) ?: [] as $record) {
                if (\is_string($record['ipv6'] ?? null)) {
                    $found[] = $record['ipv6'];
                }
            }
        }

        return $found;
    }
}
