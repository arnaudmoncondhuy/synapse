<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit\Bridge;

use ArnaudMoncondhuy\Synapse\AddedServerRefused;
use ArnaudMoncondhuy\Synapse\Bridge\Mcp\Client\AddressGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Une adresse donnée par une personne mène à une machine publique, en https, ou à une adresse
 * interne que l'application a ouverte.
 */
final class AddressGuardTest extends TestCase
{
    #[DataProvider('refused')]
    public function testAnAddressThatIsNotAPublicOneInHttpsIsRefused(string $url, string $reason): void
    {
        $guard = new AddressGuard(['http://192.168.1.20:8123', ''], self::names(...));

        try {
            $guard->check($url);
            self::fail($url.' ne doit pas passer.');
        } catch (AddedServerRefused $refused) {
            self::assertSame($reason, $refused->reason, $url);
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function refused(): iterable
    {
        foreach ([
            'http://public.example/mcp' => AddedServerRefused::ADDRESS,
            'https://127.0.0.1/' => AddedServerRefused::ADDRESS,
            'https://10.1.2.3/' => AddedServerRefused::ADDRESS,
            'https://169.254.169.254/latest/meta-data' => AddedServerRefused::ADDRESS,
            'https://100.100.1.1/' => AddedServerRefused::ADDRESS,
            'https://0.0.0.0/' => AddedServerRefused::ADDRESS,
            'https://[::1]/' => AddedServerRefused::ADDRESS,
            'https://[fd00::1]/' => AddedServerRefused::ADDRESS,
            'https://[::ffff:127.0.0.1]/' => AddedServerRefused::ADDRESS,
            'https://[64:ff9b::7f00:1]/' => AddedServerRefused::ADDRESS,
            'https://2130706433/' => AddedServerRefused::INVALID,
            'https://0x7f.1/' => AddedServerRefused::INVALID,
            'https://127.1/' => AddedServerRefused::INVALID,
            'https://public.example.0x7f000001/' => AddedServerRefused::INVALID,
            'https://interne.example/' => AddedServerRefused::ADDRESS,
            'https://moitie.example/' => AddedServerRefused::ADDRESS,
            'https://192.168.1.20:8123/' => AddedServerRefused::ADDRESS,
            'http://192.168.1.20/' => AddedServerRefused::ADDRESS,
            'http://192.168.1.21:8123/' => AddedServerRefused::ADDRESS,
            'https://personne.example/' => AddedServerRefused::UNREACHABLE,
            'ftp://public.example/' => AddedServerRefused::INVALID,
            'javascript:alert(1)' => AddedServerRefused::INVALID,
            'https://anne:cle@public.example/' => AddedServerRefused::INVALID,
            'https://public.example\\@10.0.0.1/' => AddedServerRefused::INVALID,
            'https://public.example/ a' => AddedServerRefused::INVALID,
            "https://public.example/\r\nHost: x" => AddedServerRefused::INVALID,
            'https://public.example/#x' => AddedServerRefused::INVALID,
            'https:///mcp' => AddedServerRefused::INVALID,
            'https://public.example:99999/' => AddedServerRefused::INVALID,
        ] as $url => $reason) {
            yield $url => [$url, $reason];
        }
    }

    public function testAPublicAddressAndAnOpenedOneGiveTheVerifiedMachineToConnectTo(): void
    {
        $guard = new AddressGuard(['http://192.168.1.20:8123', 'http://maison.local:8123'], self::names(...));

        self::assertSame(['host' => 'public.example', 'ip' => '93.184.216.34'], $guard->check('https://Public.Example:8443/mcp?a=1'));
        self::assertSame(['host' => '192.168.1.20', 'ip' => '192.168.1.20'], $guard->check('http://192.168.1.20:8123/mcp'));
        self::assertSame(['host' => 'maison.local', 'ip' => '192.168.1.30'], $guard->check('http://maison.local:8123/mcp'));

        $this->expectException(AddedServerRefused::class);
        $guard->check('http://192.168.1.20:8123/mcp', false);
    }

    public function testAnInternalAddressIsOpenedByItsWholeOrigin(): void
    {
        foreach (['192.168.1.0/24', 'http://192.168.1.20:8123/mcp', '192.168.1.20'] as $vague) {
            try {
                new AddressGuard([$vague]);
                self::fail($vague.' n\'est pas une origine.');
            } catch (\InvalidArgumentException $refusal) {
                self::assertStringContainsString($vague, $refusal->getMessage());
            }
        }
    }

    /**
     * @return list<string>
     */
    private static function names(string $host): array
    {
        return ['public.example' => ['93.184.216.34'], 'interne.example' => ['10.0.0.8'], 'moitie.example' => ['93.184.216.34', '::1'], '2130706433' => ['127.0.0.1'], 'maison.local' => ['192.168.1.30']][$host] ?? [];
    }
}
