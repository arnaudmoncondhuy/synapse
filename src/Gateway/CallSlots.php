<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Gateway;

use Psr\Cache\CacheItemPoolInterface;

/**
 * Les places d'une personne : combien de ses appels peuvent être en route à la fois. Elles se
 * tiennent dans le cache que partagent les processus de l'application, et une place qu'un processus
 * mort n'a pas rendue se libère d'elle-même.
 *
 * Deux appels qui partent au même instant peuvent prendre la même place : le nombre est une borne à
 * quelques appels près. Un appel sans compte, ou une application sans cache, n'est pas borné.
 *
 * @internal
 */
final class CallSlots
{
    /** Le plus d'appels d'une même personne en route à la fois. */
    public const int PER_PERSON = 10;

    /** Combien de secondes une place qui n'est pas rendue reste prise. */
    private const int SECONDS = 600;

    /** @var \WeakMap<OpenCall, array{string, string}> */
    private \WeakMap $held;

    public function __construct(
        private readonly ?CacheItemPoolInterface $cache = null,
    ) {
        $this->held = new \WeakMap();
    }

    /**
     * Prend une place pour cet appel ; faux quand la personne n'en a plus.
     */
    public function take(OpenCall $call): bool
    {
        $account = $call->context->account;

        if (null === $this->cache || null === $account || isset($this->held[$call])) {
            return true;
        }

        if ($this->takeOne($call, $account)) {
            return true;
        }

        // Un flux abandonné garde sa place tant que PHP n'a pas rendu sa mémoire.
        if (0 === \count($this->held)) {
            return false;
        }

        gc_collect_cycles();

        return $this->takeOne($call, $account);
    }

    private function takeOne(OpenCall $call, string $account): bool
    {
        if (null === $this->cache) {
            return true;
        }

        $mark = bin2hex(random_bytes(8));

        for ($place = 1; $place <= self::PER_PERSON; ++$place) {
            $key = \sprintf('synapse_call_slot_%s_%d', hash('sha256', $account), $place);
            $item = $this->cache->getItem($key);

            if ($item->isHit()) {
                continue;
            }

            // Un cache qui n'écrit pas ne retient personne.
            if (!$this->cache->save($item->set($mark)->expiresAfter(self::SECONDS))) {
                return true;
            }

            if ($mark === $this->cache->getItem($key)->get()) {
                $this->held[$call] = [$key, $mark];

                return true;
            }
        }

        return false;
    }

    /**
     * La place d'un appel passe au suivant de la même demande, sans se libérer entre les deux.
     */
    public function pass(OpenCall $from, OpenCall $to): void
    {
        if (isset($this->held[$from])) {
            $this->held[$to] = $this->held[$from];
            unset($this->held[$from]);
        }
    }

    /**
     * Rend la place de cet appel, s'il en tient une.
     */
    public function release(OpenCall $call): void
    {
        if (!isset($this->held[$call])) {
            return;
        }

        [$key, $mark] = $this->held[$call];
        unset($this->held[$call]);

        if ($mark === $this->cache?->getItem($key)->get()) {
            $this->cache->deleteItem($key);
        }
    }
}
