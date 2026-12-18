<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Agent;

use ArnaudMoncondhuy\Synapse\CallContext;
use ArnaudMoncondhuy\Synapse\FromContext;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Tool\ExecutionReference;
use Symfony\AI\Platform\Tool\Tool;

/**
 * Les paramètres d'outil qui viennent du contexte ({@see FromContext}) : retirés de ce que le
 * modèle voit, remplis au moment de l'appel.
 *
 * @internal
 */
final class ContextArguments
{
    public const string MISSING = 'Cet outil ne sert pas ici : il demande %s, que cette réponse n\'a pas.';

    private const array SAID = [FromContext::ACCOUNT => 'une personne connectée', FromContext::SUBJECT => 'un sujet', FromContext::CONVERSATION => 'un fil de discussion'];

    /** @var array<string, array<string, array{string, bool}>> */
    private static array $known = [];

    /**
     * L'outil tel que le modèle le voit : sans ses paramètres tirés du contexte.
     */
    public static function hidden(Tool $tool): Tool
    {
        $imposed = self::of($tool->getReference());
        $parameters = $tool->getParameters();

        if ([] === $imposed || null === $parameters) {
            return $tool;
        }

        $properties = $parameters['properties'];
        $required = $parameters['required'];

        foreach (array_keys($imposed) as $name) {
            unset($properties[$name]);
            $required = array_values(array_filter($required, static fn (string $kept): bool => $kept !== $name));
        }

        $parameters['properties'] = $properties;
        $parameters['required'] = $required;

        return new Tool($tool->getReference(), $tool->getName(), $tool->getDescription(), $parameters, $tool->getMetadata());
    }

    /**
     * L'appel avec ses paramètres tirés du contexte, ou la phrase qui dit au modèle pourquoi
     * l'outil ne sert pas ici.
     */
    public static function imposed(ToolCall $call, ExecutionReference $reference, ?CallContext $context): ToolCall|string
    {
        $imposed = self::of($reference);

        if ([] === $imposed) {
            return $call;
        }

        $arguments = $call->getArguments();

        foreach ($imposed as $name => [$field, $nullable]) {
            $value = match ($field) {
                FromContext::ACCOUNT => $context?->account,
                FromContext::SUBJECT => $context?->subject,
                default => $context?->conversation,
            };

            if (null === $value && !$nullable) {
                return \sprintf(self::MISSING, self::SAID[$field] ?? $field);
            }

            $arguments[$name] = $value;
        }

        return new ToolCall($call->getId(), $call->getName(), $arguments);
    }

    /**
     * @return array<string, array{string, bool}> le champ du contexte et s'il peut manquer, par paramètre
     */
    private static function of(ExecutionReference $reference): array
    {
        $key = $reference->getClass().'::'.$reference->getMethod();

        if (isset(self::$known[$key])) {
            return self::$known[$key];
        }

        $imposed = [];

        if (method_exists($reference->getClass(), $reference->getMethod())) {
            foreach (new \ReflectionMethod($reference->getClass(), $reference->getMethod())->getParameters() as $parameter) {
                foreach ($parameter->getAttributes(FromContext::class) as $attribute) {
                    $imposed[$parameter->getName()] = [$attribute->newInstance()->field, $parameter->allowsNull()];
                }
            }
        }

        return self::$known[$key] = $imposed;
    }
}
