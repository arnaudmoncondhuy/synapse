<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Mcp;

use ArnaudMoncondhuy\Synapse\Agent\Authorship;
use ArnaudMoncondhuy\Synapse\Agent\ComputedResult;
use ArnaudMoncondhuy\Synapse\Agent\ContextArguments;
use ArnaudMoncondhuy\Synapse\Agent\NeedsFeature;
use ArnaudMoncondhuy\Synapse\Agent\OutsideText;
use ArnaudMoncondhuy\Synapse\Agent\ReadPage;
use ArnaudMoncondhuy\Synapse\Agent\ToolFailure;
use ArnaudMoncondhuy\Synapse\CallContext;
use ArnaudMoncondhuy\Synapse\Features;
use ArnaudMoncondhuy\Synapse\Gateway\GestureQuota;
use ArnaudMoncondhuy\Synapse\McpCall;
use ArnaudMoncondhuy\Synapse\McpCallAccount;
use ArnaudMoncondhuy\Synapse\McpCalls;
use ArnaudMoncondhuy\Synapse\SetBy;
use ArnaudMoncondhuy\Synapse\SettingsStore;
use ArnaudMoncondhuy\Synapse\ToolAccess;
use Mcp\Exception\ToolCallException;
use Mcp\Server\ClientGateway;
use Mcp\Server\Handler\ToolHandlerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\AI\Agent\Toolbox\Exception\ToolExecutionExceptionInterface;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Tool\ExecutionReference;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Un outil servi au serveur MCP : le droit de la personne se vérifie à chaque appel, puis l'outil
 * s'exécute comme pour l'assistant.
 *
 * Chaque appel, permis ou non, s'inscrit au relevé avec les noms de ses paramètres, jamais leurs
 * valeurs. Un relevé qui ne s'écrit pas ne casse jamais l'appel. Un refus qu'un outil écrit pour
 * le client ({@see ToolCallException}) lui parvient tel quel ; toute autre panne se dit par
 * {@see ToolFailure}. Le compte de l'appel est celui que l'application donne ({@see McpCallAccount}),
 * ou la personne du jeton. Ce que l'outil écrit est fixé par un service relié ({@see Authorship}),
 * et l'agent qui appelle est suivi ({@see AgentWatch}).
 *
 * @internal
 */
final readonly class McpToolHandler implements ToolHandlerInterface
{
    public const string REFUSED = 'Vous n\'avez pas le droit d\'utiliser cet outil.';

    public const string SWITCHED_OFF = 'Cette option est coupée : l\'outil ne s\'emploie pas.';

    public const string GESTURE_LIMIT = 'Pas fait : cette personne a déjà fait « %s » autant de fois que les réglages le permettent pour le moment. Elle pourra recommencer plus tard.';

    public const string TOO_FAST = 'Trop d\'appels en une minute pour cette personne : attendez un peu avant de recommencer.';

    public function __construct(
        private ToolboxInterface $tools,
        private ToolAccess $access,
        private string $name,
        private string $class,
        private ?McpCalls $calls = null,
        private ClockInterface $clock = new NativeClock(),
        private ?TokenStorageInterface $tokens = null,
        private ?LoggerInterface $logger = null,
        private ?ExecutionReference $reference = null,
        private ?SettingsStore $settings = null,
        private ?Features $features = null,
        private ?McpCallAccount $callAccount = null,
        private ?Authorship $authorship = null,
        private ?AgentWatch $watch = null,
        private ?GestureQuota $quota = null,
    ) {
    }

    public function execute(array $arguments, ClientGateway $gateway): mixed
    {
        $start = hrtime(true);
        $outcome = McpCall::FAILED;
        $this->watch?->seen($this->account());

        try {
            if (!$this->access->allows($this->name, $this->class)) {
                $outcome = McpCall::REFUSED;

                throw new ToolCallException(self::REFUSED);
            }

            if ((is_subclass_of($this->class, NeedsFeature::class) && !(null !== $this->features && $this->features->enabled($this->class::feature(), $this->account()))) || false === $this->features?->toolOn($this->name)) {
                $outcome = McpCall::REFUSED;

                throw new ToolCallException(self::SWITCHED_OFF);
            }

            if ($this->tooFast()) {
                $outcome = McpCall::REFUSED;

                throw new ToolCallException(self::TOO_FAST);
            }

            $call = new ToolCall('mcp', $this->name, $arguments);
            $call = null === $this->reference ? $call : ContextArguments::imposed($call, $this->reference, new CallContext($this->account()));

            if (\is_string($call)) {
                $outcome = McpCall::REFUSED;

                throw new ToolCallException($call);
            }

            if (false === $this->quota?->allows($this->name, $this->account())) {
                $outcome = McpCall::REFUSED;

                throw new ToolCallException(\sprintf(self::GESTURE_LIMIT, $this->name));
            }

            $tools = $this->tools;
            $result = null === $this->authorship ? $tools->execute($call)->getResult() : $this->authorship->during(SetBy::Connector, static fn (): mixed => $tools->execute($call)->getResult());
            $outcome = McpCall::DONE;
            $this->quota?->record($this->name, $this->account());

            if ($result instanceof OutsideText || $result instanceof ComputedResult || $result instanceof ReadPage) {
                return $result->told();
            }

            return $result;
        } catch (ToolExecutionExceptionInterface $failure) {
            throw new ToolCallException(self::writtenRefusal($failure) ?? ToolFailure::toldFor($this->name, $failure), previous: $failure);
        } finally {
            $this->record($arguments, intdiv(hrtime(true) - $start, 1_000_000), $outcome);
        }
    }

    private function tooFast(): bool
    {
        $limit = $this->settings?->current()?->settings()->mcpCallsPerMinute();
        $account = $this->account();

        return null !== $limit && null !== $account && null !== $this->calls && $this->calls->countSince($account, $this->clock->now()->modify('-1 minute')) >= $limit;
    }

    /**
     * Le message d'un refus que l'outil a écrit pour le client, s'il en a levé un.
     */
    private static function writtenRefusal(\Throwable $failure): ?string
    {
        for ($cause = $failure; null !== $cause; $cause = $cause->getPrevious()) {
            if ($cause instanceof ToolCallException) {
                return $cause->getMessage();
            }
        }

        return null;
    }

    private function account(): ?string
    {
        $account = null === $this->callAccount ? $this->tokens?->getToken()?->getUserIdentifier() : $this->callAccount->account();

        return null === $account || '' === $account ? null : $account;
    }

    /**
     * @param array<mixed>                                   $arguments
     * @param McpCall::DONE|McpCall::REFUSED|McpCall::FAILED $outcome
     */
    private function record(array $arguments, int $durationMs, string $outcome): void
    {
        if (null === $this->calls) {
            return;
        }

        $parameters = array_values(array_filter(array_map(strval(...), array_keys($arguments)), static fn (string $name): bool => !str_starts_with($name, '_')));

        try {
            $this->calls->add(new McpCall(Uuid::v7()->toRfc4122(), $this->clock->now(), $this->name, $this->account(), $parameters, $durationMs, $outcome));
        } catch (\Throwable $unwritten) {
            $this->logger?->error('L\'appel de l\'outil « {tool} » par le serveur MCP n\'a pas pu s\'inscrire au relevé.', ['tool' => $this->name, 'exception' => $unwritten]);
        }
    }
}
