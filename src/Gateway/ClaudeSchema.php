<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Gateway;

/**
 * Un schéma écrit avec les seuls mots de JSON Schema : Claude refuse la demande qui en porte un
 * autre. Le `nullable` d'OpenAPI se dit alors par le type `null` ; les mots propres à un autre outil
 * (`x-…`, `example`, `propertyOrdering`) s'en vont.
 *
 * @internal
 */
final class ClaudeSchema
{
    /** Les mots dont la valeur est un schéma. */
    private const array ONE = ['items', 'contains', 'not', 'if', 'then', 'else', 'propertyNames', 'additionalProperties', 'unevaluatedItems', 'unevaluatedProperties'];

    /** Les mots dont la valeur est une liste de schémas. */
    private const array SEVERAL = ['anyOf', 'allOf', 'oneOf', 'prefixItems'];

    /** Les mots dont la valeur range des schémas sous des noms libres. */
    private const array NAMED = ['properties', 'patternProperties', '$defs', 'definitions', 'dependentSchemas'];

    /** Les autres mots de JSON Schema. */
    private const array PLAIN = [
        '$schema', '$id', '$ref', '$anchor', '$comment', 'type', 'enum', 'const', 'title', 'description', 'default', 'examples',
        'required', 'dependentRequired', 'minProperties', 'maxProperties', 'minItems', 'maxItems', 'uniqueItems', 'minContains', 'maxContains',
        'minimum', 'maximum', 'exclusiveMinimum', 'exclusiveMaximum', 'multipleOf', 'minLength', 'maxLength', 'pattern', 'format',
        'readOnly', 'writeOnly', 'deprecated', 'contentEncoding', 'contentMediaType', 'contentSchema',
    ];

    /**
     * @param array<mixed> $schema
     *
     * @return array<mixed>
     */
    public static function clean(array $schema): array
    {
        $nullable = true === ($schema['nullable'] ?? null);
        $clean = [];

        foreach ($schema as $word => $value) {
            if (\in_array($word, self::ONE, true)) {
                $clean[$word] = \is_array($value) ? self::clean($value) : $value;
            } elseif (\in_array($word, self::SEVERAL, true) || \in_array($word, self::NAMED, true)) {
                $clean[$word] = \is_array($value) ? array_map(static fn (mixed $one): mixed => \is_array($one) ? self::clean($one) : $one, $value) : $value;
            } elseif (\in_array($word, self::PLAIN, true)) {
                $clean[$word] = $value;
            }
        }

        return $nullable ? self::orNull($clean) : $clean;
    }

    /**
     * @param array<mixed> $schema
     *
     * @return array<mixed>
     */
    private static function orNull(array $schema): array
    {
        if ([] !== array_intersect(['enum', 'const', 'allOf', 'anyOf', 'oneOf', '$ref'], array_keys($schema))) {
            return ['anyOf' => [$schema, ['type' => 'null']]];
        }

        if (isset($schema['type'])) {
            $schema['type'] = array_values(array_unique([...(array) $schema['type'], 'null']));
        }

        return $schema;
    }
}
