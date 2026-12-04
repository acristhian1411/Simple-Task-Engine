<?php

/**
 * Reglas de clasificación de los hallazgos de Psalm.
 *
 * Gana la primera categoría que coincida. El campo is_security de Psalm fuerza
 * la categoría "Seguridad" (tiene prioridad sobre estas reglas).
 *
 * Equivalente a config/categories.json de psalm-revere.
 */
return [
    'fallback' => ['id' => 'other', 'label' => 'Sin clasificar'],
    'categories' => [
        [
            'id' => 'security',
            'label' => 'Seguridad',
            'rules' => [
                ['match' => 'prefix', 'value' => 'Tainted'],
                ['match' => 'exact', 'value' => 'ForbiddenCode'],
            ],
        ],
        [
            'id' => 'missing-types',
            'label' => 'Tipos faltantes',
            'rules' => [
                ['match' => 'regex', 'value' => '^Missing(?!Docblock)\w*Type$'],
            ],
        ],
        [
            'id' => 'null-safety',
            'label' => 'Null safety',
            'rules' => [
                ['match' => 'regex', 'value' => '^(PossiblyNull\w*|PossiblyFalse\w*|Null\w+|NullableReturnStatement|InvalidNullableReturnType)$'],
            ],
        ],
        [
            'id' => 'undefined',
            'label' => 'Elementos indefinidos',
            'rules' => [
                ['match' => 'prefix', 'value' => 'Undefined'],
                ['match' => 'exact', 'value' => 'MissingFile'],
            ],
        ],
        [
            'id' => 'dead-code',
            'label' => 'Código muerto y redundante',
            'rules' => [
                ['match' => 'prefix', 'value' => 'Unused'],
                ['match' => 'prefix', 'value' => 'PossiblyUnused'],
                ['match' => 'prefix', 'value' => 'Redundant'],
                ['match' => 'exact', 'value' => 'UnevaluatedCode'],
                ['match' => 'exact', 'value' => 'TypeDoesNotContainType'],
                ['match' => 'exact', 'value' => 'DocblockTypeContradiction'],
                ['match' => 'exact', 'value' => 'ParadoxicalCondition'],
            ],
        ],
        [
            'id' => 'deprecation',
            'label' => 'Obsolescencia',
            'rules' => [
                ['match' => 'prefix', 'value' => 'Deprecated'],
            ],
        ],
        [
            'id' => 'docs',
            'label' => 'Documentación y docblocks',
            'rules' => [
                ['match' => 'regex', 'value' => 'Docblock'],
            ],
        ],
        [
            'id' => 'type-safety',
            'label' => 'Seguridad de tipos',
            'rules' => [
                ['match' => 'prefix', 'value' => 'Mixed'],
                ['match' => 'prefix', 'value' => 'Invalid'],
                ['match' => 'prefix', 'value' => 'PossiblyInvalid'],
                ['match' => 'regex', 'value' => 'TypeCoercion$'],
                ['match' => 'regex', 'value' => '^(LessSpecific\w*|MoreSpecific\w*|ImplicitToStringCast|TooManyArguments|TooFewArguments|InaccessibleMethod|InaccessibleProperty)$'],
            ],
        ],
        [
            'id' => 'style',
            'label' => 'Estilo y buenas prácticas',
            'rules' => [
                ['match' => 'exact', 'value' => 'ClassMustBeFinal'],
                ['match' => 'prefix', 'value' => 'MissingOverride'],
                ['match' => 'prefix', 'value' => 'MissingImmutable'],
            ],
        ],
    ],
];
