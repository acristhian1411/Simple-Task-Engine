<?php

namespace App\Services\Psalm;

/**
 * Asigna una categoría a cada hallazgo de Psalm.
 *
 * Las reglas viven en config/psalm-categories.php y son las mismas que usa
 * psalm-revere (config/categories.json): gana la primera categoría que coincide.
 * El campo is_security de Psalm fuerza la categoría "Seguridad".
 */
class PsalmClassifier
{
    /**
     * Reglas por tipo: coincidencia exacta, por prefijo o por expresión regular.
     */
    private function matcher(string $match, string $value): ?callable
    {
        return match ($match) {
            'exact' => fn (string $type) => $type === $value,
            'prefix' => fn (string $type) => str_starts_with($type, $value),
            'regex' => fn (string $type) => (bool) preg_match('/' . str_replace('/', '\/', $value) . '/', $type),
            default => null,
        };
    }

    /** @var array<int, array{id: string, label: string, tests: array<int, callable>}> */
    private array $categories = [];

    /** @var array{id: string, label: string} */
    private array $fallback = ['id' => 'other', 'label' => 'Sin clasificar'];

    public function __construct(?array $config = null)
    {
        $config ??= config('psalm-categories');

        if (!is_array($config) || !isset($config['categories']) || !is_array($config['categories']) || !isset($config['fallback']['id'])) {
            throw new \InvalidArgumentException('psalm-categories.php inválido: se requieren "fallback" y "categories".');
        }

        $this->fallback = [
            'id' => $config['fallback']['id'],
            'label' => $config['fallback']['label'] ?? $config['fallback']['id'],
        ];

        $seen = [];
        foreach ($config['categories'] as $cat) {
            if (empty($cat['id']) || empty($cat['label']) || !is_array($cat['rules'] ?? null)) {
                throw new \InvalidArgumentException('Categoría de Psalm inválida: ' . json_encode($cat));
            }
            if (isset($seen[$cat['id']])) {
                throw new \InvalidArgumentException('Categoría de Psalm duplicada: ' . $cat['id']);
            }
            $seen[$cat['id']] = true;

            $tests = [];
            foreach ($cat['rules'] as $rule) {
                $test = $this->matcher($rule['match'] ?? '', $rule['value'] ?? '');
                if ($test === null || !is_string($rule['value'] ?? null)) {
                    throw new \InvalidArgumentException("Regla inválida en \"{$cat['id']}\": " . json_encode($rule));
                }
                $tests[] = $test;
            }

            $this->categories[] = ['id' => $cat['id'], 'label' => $cat['label'], 'tests' => $tests];
        }
    }

    /**
     * Devuelve { id, label }. Un hallazgo pertenece a una sola categoría.
     */
    public function classify(array $finding): array
    {
        // Psalm marca explícitamente los hallazgos de seguridad: tiene prioridad sobre las reglas.
        if (!empty($finding['isSecurity'])) {
            foreach ($this->categories as $cat) {
                if ($cat['id'] === 'security') {
                    return ['id' => $cat['id'], 'label' => $cat['label']];
                }
            }
        }

        $type = $finding['type'] ?? '';
        foreach ($this->categories as $cat) {
            foreach ($cat['tests'] as $test) {
                if ($test($type)) {
                    return ['id' => $cat['id'], 'label' => $cat['label']];
                }
            }
        }

        return $this->fallback;
    }

    /**
     * Clasifica todos los hallazgos en el sitio.
     *
     * @param  array<int, array>  $findings
     */
    public function classifyAll(array $findings): array
    {
        foreach ($findings as $i => $f) {
            $findings[$i]['category'] = $this->classify($f);
        }

        return $findings;
    }

    /**
     * Todas las categorías con su etiqueta, para las facetas del resumen.
     *
     * @return array<int, array{id: string, label: string}>
     */
    public function allCategories(): array
    {
        $out = array_map(fn (array $c) => ['id' => $c['id'], 'label' => $c['label']], $this->categories);

        return array_merge($out, [$this->fallback]);
    }

    /**
     * Etiqueta de una categoría por id (para mostrar el nombre sin guardado la faceta).
     */
    public function labelOf(string $id): string
    {
        foreach ($this->categories as $cat) {
            if ($cat['id'] === $id) {
                return $cat['label'];
            }
        }

        return $id === $this->fallback['id'] ? $this->fallback['label'] : $id;
    }
}
