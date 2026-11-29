<?php

namespace App\Http\Requests\Concerns;

use Illuminate\Support\Arr;
use Illuminate\Validation\Validator;

/**
 * 11-security-hardening.md §11.6: input keys not declared in rules() are rejected,
 * not silently dropped (the equivalent of the old `.strict()` schemas).
 * Wildcard rules (`items.*.id`) are honoured. A declared key with no child rules
 * (e.g. 'meta' => 'array') accepts its own children.
 */
trait RejectsUnknownFields
{
    /** Framework fields that are never part of a request's data. */
    protected array $ignoredInputKeys = ['_token', '_method'];

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            foreach ($this->unknownFields() as $field) {
                $validator->errors()->add($field, 'This field is not allowed.');
            }
        });
    }

    /** @return list<string> */
    protected function unknownFields(): array
    {
        $declared = array_map('strval', array_keys($this->rules()));
        $input = Arr::except($this->all(), $this->ignoredInputKeys);

        $unknown = [];
        foreach (array_keys(Arr::dot($input)) as $key) {
            if (! $this->isDeclared((string) $key, $declared)) {
                $unknown[] = $this->topUnknownSegment((string) $key, $declared);
            }
        }

        return array_values(array_unique($unknown));
    }

    private function isDeclared(string $key, array $declared): bool
    {
        foreach ($declared as $rule) {
            if (preg_match($this->patternFor($rule), $key)) {
                return true;
            }

            // Children of a declared key that has no rules of its own below it.
            if (preg_match($this->patternFor($rule, prefix: true), $key) && ! $this->hasChildRules($rule, $declared)) {
                return true;
            }
        }

        return false;
    }

    private function hasChildRules(string $rule, array $declared): bool
    {
        foreach ($declared as $other) {
            if (str_starts_with($other, $rule.'.')) {
                return true;
            }
        }

        return false;
    }

    /** Report the shortest unknown path: "b" for an unknown "b.c", "items.0.foo" for a nested one. */
    private function topUnknownSegment(string $key, array $declared): string
    {
        $segments = explode('.', $key);
        for ($n = 1; $n <= count($segments); $n++) {
            $path = implode('.', array_slice($segments, 0, $n));
            if (! $this->isKnownPath($path, $n, $declared)) {
                return $path;
            }
        }

        return $key;
    }

    /** A path is known when it equals the first $depth segments of some declared rule. */
    private function isKnownPath(string $path, int $depth, array $declared): bool
    {
        foreach ($declared as $rule) {
            $ruleSegments = explode('.', $rule);
            if (count($ruleSegments) < $depth) {
                continue;
            }
            if (preg_match($this->patternFor(implode('.', array_slice($ruleSegments, 0, $depth))), $path)) {
                return true;
            }
        }

        return false;
    }

    private function patternFor(string $rule, bool $prefix = false): string
    {
        $regex = str_replace('\*', '[^.]+', preg_quote($rule, '#'));

        return $prefix ? '#^'.$regex.'\..+$#' : '#^'.$regex.'$#';
    }
}
