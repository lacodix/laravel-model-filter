<?php

namespace Lacodix\LaravelModelFilter\Filters;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Lacodix\LaravelModelFilter\Enums\FilterMode;
use Lacodix\LaravelModelFilter\Exceptions\InvalidArgumentException;

/**
 * @template TModel of Model
 *
 * @extends BelongsToFilter<TModel>
 */
class BelongsToManyFilter extends BelongsToFilter
{
    public function relationKeyColumn(): string
    {
        return $this->idColumn;
    }

    public function relationTitleColumn(): string
    {
        return $this->titleColumn ?? throw new InvalidArgumentException('The title column must be set.');
    }

    /**
     * @return class-string<Model>
     */
    public function relationModel(): string
    {
        return $this->relationQuery()->getModel()::class;
    }

    /**
     * @param  Builder<TModel> $query
     *
     * @return Builder<TModel>
     */
    public function applyFilter(Builder $query): Builder
    {
        return $query
            ->when(
                $this->isInverted(),
                fn (Builder $query) => $this->applyInvertedFilter($query),
                fn (Builder $query) => $query->has($this->field, callback: fn (Builder $query) => $this->getFilterQuery($query))
            );
    }

    protected function isInverted(): bool
    {
        return $this->mode === FilterMode::NOT_CONTAINS;
    }

    /**
     * @param  Builder<TModel> $query
     *
     * @return Builder<TModel>
     */
    protected function applyInvertedFilter(Builder $query): Builder
    {
        return $query->whereDoesntHave(
            $this->field,
            callback: fn (Builder $query) => $this->getFilterQuery($query)
        );
    }

    /**
     * @param  Builder<TModel> $query
     *
     * @return Builder<TModel>
     */
    protected function getFilterQuery(Builder $query): Builder
    {
        return match ($this->mode) {
            FilterMode::CONTAINS,
            FilterMode::NOT_CONTAINS => $this->relationContainsQuery($query),
            default => $this->relationEqualQuery($query),
        };
    }

    /**
     * @param  Builder<TModel> $query
     *
     * @return Builder<TModel>
     */
    protected function relationContainsQuery(Builder $query): Builder
    {
        return $query->whereIn(
            $this->relationQuery()->qualifyColumn($this->idColumn),
            array_intersect(Arr::wrap($this->filterValues()), $this->options())
        );
    }

    /**
     * @param  Builder<TModel> $query
     *
     * @return Builder<TModel>
     */
    protected function relationNotContainsQuery(Builder $query): Builder
    {
        return $query->whereNotIn(
            $this->relationQuery()->qualifyColumn($this->idColumn),
            array_intersect(Arr::wrap($this->filterValues()), $this->options())
        );
    }

    /**
     * @param  Builder<TModel> $query
     *
     * @return Builder<TModel>
     */
    protected function relationEqualQuery(Builder $query): Builder
    {
        return $query
            ->when(
                in_array($this->filterValues(), $this->options()),
                fn ($query) => $query->where(
                    $this->relationQuery()->qualifyColumn($this->idColumn),
                    $this->filterValues()
                )
            );
    }

    protected function filterValues(): mixed
    {
        return $this->getValue();
    }
}
