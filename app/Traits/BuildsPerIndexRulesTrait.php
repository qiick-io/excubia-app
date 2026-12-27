<?php

declare(strict_types=1);

namespace App\Traits;

/**
 * Builds the rules of the pushed lists (`report.checks`, `exceptions.groups`) per index, as
 * `/api/v1/runtime` does since #195 (#238). The validator expands a wildcard rule over the whole
 * flattened subtree it covers, so unknown fields a later excubia-core nests inside a check or a
 * group (core 1.1 may add any) were walked once per rule: about 0.4 s for 1 MB.
 *
 * The expansion yields the keys the wildcard would, in the same order (rule by rule, then index
 * by index), and names them in messages as the validator names a wildcard's keys (raw, not
 * `first seen`). Lists that fail the parent shape or size rule are skipped before expanding
 * any child rules.
 */
trait BuildsPerIndexRulesTrait
{
    /** @var array<string, string> the expanded keys, each displayed as itself */
    private array $perIndexAttributes = [];

    /**
     * Custom attribute names (FormRequest): the keys perIndexRules() built from a wildcard.
     *
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return $this->perIndexAttributes;
    }

    /**
     * @param  array<string, mixed>  $rules  keys may contain `*`
     * @param  array<string, int>  $listLimits  parent paths and their cardinality limits
     * @return array<string, mixed>
     */
    private function perIndexRules(array $rules, array $listLimits): array
    {
        $payload = $this->validationData();
        $expanded = [];

        foreach ($rules as $key => $fieldRules) {
            foreach (self::perIndexKeys(explode('.', $key), $payload, '', '', $listLimits) as $expandedKey) {
                $expanded[$expandedKey] = $fieldRules;

                if (str_contains($key, '*') && ! str_contains($expandedKey, '*')) {
                    $this->perIndexAttributes[$expandedKey] = $expandedKey;
                }
            }
        }

        return $expanded;
    }

    /**
     * The keys of one rule: a named segment always continues (the validator fills a missing
     * field with null), a `*` continues once per element of an array and matches nothing on
     * a value that is no array.
     *
     * @param  list<string>  $segments
     * @param  array<string, int>  $listLimits
     * @return list<string>
     */
    private static function perIndexKeys(array $segments, mixed $value, string $prefix, string $pattern, array $listLimits): array
    {
        if ($segments === []) {
            return [rtrim($prefix, '.')];
        }

        $segment = array_shift($segments);

        if ($segment !== '*') {
            return self::perIndexKeys($segments, is_array($value) ? ($value[$segment] ?? null) : null, $prefix.$segment.'.', $pattern.$segment.'.', $listLimits);
        }

        if (! is_array($value) || ! array_is_list($value) || count($value) > $listLimits[rtrim($pattern, '.')]) {
            return [];
        }

        $keys = [];

        foreach ($value as $index => $element) {
            array_push($keys, ...self::perIndexKeys($segments, $element, $prefix.$index.'.', $pattern.'*.', $listLimits));
        }

        return $keys;
    }
}
