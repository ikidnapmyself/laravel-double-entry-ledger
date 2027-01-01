<?php

namespace Ikidnapmyself\DoubleEntryLedger\Database;

use Ikidnapmyself\DoubleEntryLedger\Exceptions\AppendOnlyViolation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Refuses the bulk writes that skip a model's events. Raw queries still reach the tables, and the verifier is
 * what finds those.
 *
 * @template TModel of Model
 *
 * @extends Builder<TModel>
 */
final class AppendOnlyBuilder extends Builder
{
    /**
     * Writes that Eloquent hands to the query builder through __call.
     */
    private const FORWARDED = ['truncate', 'updatefrom', 'updateorinsert'];

    public function update(array $values): never
    {
        $this->refuse();
    }

    public function upsert(array $values, $uniqueBy, $update = null): never
    {
        $this->refuse();
    }

    /**
     * @param  string|array<int, string>|null  $column
     */
    public function touch($column = null): never
    {
        $this->refuse();
    }

    public function increment($column, $amount = 1, array $extra = []): never
    {
        $this->refuse();
    }

    public function decrement($column, $amount = 1, array $extra = []): never
    {
        $this->refuse();
    }

    public function incrementEach(array $columns, array $extra = []): never
    {
        $this->refuse();
    }

    public function decrementEach(array $columns, array $extra = []): never
    {
        $this->refuse();
    }

    public function delete(): never
    {
        $this->refuse();
    }

    public function forceDelete(): never
    {
        $this->refuse();
    }

    /**
     * @param  string  $method
     * @param  array<mixed>  $parameters
     */
    public function __call($method, $parameters)
    {
        if (in_array(strtolower($method), self::FORWARDED, true)) {
            $this->refuse();
        }

        return parent::__call($method, $parameters);
    }

    private function refuse(): never
    {
        throw new AppendOnlyViolation($this->getModel()::class.' rows are append-only.');
    }
}
