<?php

namespace Lacodix\LaravelModelFilter\Filters;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Lacodix\LaravelModelFilter\Enums\FilterMode;
use Lacodix\LaravelModelFilter\Enums\TimeframeFilterMode;
use Lacodix\LaravelModelFilter\Enums\TimeframeFilterPrecision;
use Lacodix\LaravelModelFilter\Exceptions\InvalidArgumentException;

/**
 * @template TModel of Model
 *
 * @extends BelongsToManyFilter<TModel>
 */
class BelongsToManyTimeframeFilter extends BelongsToManyFilter
{
    protected string $component = 'timeframe';

    protected string $startField;
    protected string $endField;

    protected BelongsToMany $relation;

    protected TimeframeFilterPrecision $precision = TimeframeFilterPrecision::MONTH;

    public function setPrecision(TimeframeFilterPrecision $precision): static
    {
        $this->precision = $precision;

        return $this;
    }

    public function getPrecision(): TimeframeFilterPrecision
    {
        return $this->precision;
    }

    public function timeframePrecision(): TimeframeFilterPrecision
    {
        return $this->getPrecision();
    }

    /**
     * @return array{start: string, end: string}
     */
    public function timeframePivotColumns(): array
    {
        return [
            'start' => Str::afterLast($this->startField, '.'),
            'end' => Str::afterLast($this->endField, '.'),
        ];
    }

    /**
     * Add the inclusive overlap predicate to a query that already joins the relation's pivot.
     * A null bound leaves that side of the window open.
     * Group query alternatives inside an AND-connected where() closure.
     *
     * @template TBuilder of Builder<covariant Model>
     *
     * @param  TBuilder $query
     * @param  BelongsToMany<*, *> $relation
     * @return TBuilder
     */
    public function constrainOverlap(Builder $query, BelongsToMany $relation, ?string $lower, ?string $upper): Builder
    {
        if ($lower === null && $upper === null) {
            return $query;
        }

        foreach ($query->getQuery()->wheres as $where) {
            if (str_starts_with(strtolower($where['boolean']), 'or')) {
                throw new InvalidArgumentException('Group assignment alternatives inside a where() closure before applying the overlap window.');
            }
        }

        // Bind the existing qualification hook without changing this filter's relation state.
        $filter = clone $this;
        $filter->relation = $relation;

        return $filter->applyOverlap(
            $query,
            $filter->qualifyPivotColumn($this->startField),
            $filter->qualifyPivotColumn($this->endField),
            $lower,
            $upper,
        );
    }

    /**
     * @param  Builder<TModel> $query
     *
     * @return Builder<TModel>
     */
    public function applyFilter(Builder $query): Builder
    {
        $this->relation = $query->getModel()->{$this->field}();

        return parent::applyFilter($query);
    }

    public function getTimeframeModeLabel(TimeframeFilterMode $mode): string
    {
        return match ($mode) {
            TimeframeFilterMode::CURRENT => trans('model-filter::filters.current'),
            TimeframeFilterMode::EVER => trans('model-filter::filters.ever'),
            TimeframeFilterMode::TIMEFRAME => trans('model-filter::filters.in_timeframe'),
            TimeframeFilterMode::START_IN_TIMEFRAME => trans('model-filter::filters.start_in_timeframe'),
            TimeframeFilterMode::END_IN_TIMEFRAME => trans('model-filter::filters.end_in_timeframe'),
            TimeframeFilterMode::NEVER => trans('model-filter::filters.never'),
            TimeframeFilterMode::NOT_CURRENT => trans('model-filter::filters.not_current'),
        };
    }

    public function getDateInputType(): string
    {
        return match ($this->precision) {
            TimeframeFilterPrecision::DAY => 'date',
            TimeframeFilterPrecision::MONTH => 'month',
            TimeframeFilterPrecision::YEAR => 'number',
        };
    }

    public function rules(): array
    {
        return [
            $this->queryName() => 'array',
            $this->queryName() . '.from' => 'nullable|' . $this->getDateRule(),
            $this->queryName() . '.to' => 'nullable|' . $this->getDateRule(),
            ...$this->timeframeFilterMode()->isInverted()
                ? [$this->queryName() . '.values' => 'nullable']
                : ($this->mode === FilterMode::EQUAL ? $this->singleRules() : $this->multiRules()),
        ];
    }

    public function timeframeFilterMode(): TimeframeFilterMode
    {
        $value = $this->getValue();
        $mode = is_array($value) ? ($value['mode'] ?? null) : null;

        return is_string($mode)
            ? TimeframeFilterMode::tryFrom($mode) ?? TimeframeFilterMode::EVER
            : TimeframeFilterMode::EVER;
    }

    protected function isInverted(): bool
    {
        return $this->timeframeFilterMode()->isInverted() || parent::isInverted();
    }

    protected function expectsListInput(): bool
    {
        return $this->mode !== FilterMode::EQUAL;
    }

    protected function normalizeInputValue(mixed $value): mixed
    {
        if (
            ! $this->expectsListInput()
            || ! is_array($value)
            || ! array_key_exists('values', $value)
        ) {
            return $value;
        }

        $filterValues = $value['values'];

        if (is_array($filterValues)) {
            $value['values'] = array_values($filterValues);
        } elseif (is_scalar($filterValues)) {
            $value['values'] = $filterValues === '' ? [] : [$filterValues];
        }

        return $value;
    }

    /**
     * @param  Builder<TModel> $query
     *
     * @return Builder<TModel>
     */
    protected function applyInvertedFilter(Builder $query): Builder
    {
        if ($this->timeframeFilterMode() === TimeframeFilterMode::NEVER && empty($this->filterValues())) {
            return $query->whereDoesntHave($this->field);
        }

        if ($this->timeframeFilterMode() === TimeframeFilterMode::NOT_CURRENT && empty($this->filterValues())) {
            return $query->whereDoesntHave(
                $this->field,
                fn (Builder $query) => $this->getNotCurrentTimeframeQuery($query)
            );
        }

        return parent::applyInvertedFilter($query);
    }

    protected function getFilterQuery(Builder $query): Builder
    {
        return parent::getFilterQuery($query)
            ->when(
                in_array($this->timeframeFilterMode(), [TimeframeFilterMode::CURRENT, TimeframeFilterMode::TIMEFRAME]),
                fn ($query) => $this->getTimeframeFilterQuery($query)
            )
            ->when(
                $this->timeframeFilterMode() === TimeframeFilterMode::START_IN_TIMEFRAME,
                fn ($query) => $this->getTimeframeStartFilterQuery($query)
            )
            ->when(
                $this->timeframeFilterMode() === TimeframeFilterMode::END_IN_TIMEFRAME,
                fn ($query) => $this->getTimeframeEndFilterQuery($query)
            )
            ->when(
                $this->timeframeFilterMode() === TimeframeFilterMode::NOT_CURRENT,
                fn ($query) => $this->getNotCurrentTimeframeQuery($query)
            );
    }

    protected function getTimeframeFilterQuery(Builder $query): Builder
    {
        $upper = $this->getTimeframeEnd();

        return $this->applyOverlap(
            $query,
            $this->qualifyPivotColumn($this->startField),
            $this->qualifyPivotColumn($this->endField),
            $this->getTimeframeStart(),
            $upper,
        );
    }

    protected function getNotCurrentTimeframeQuery(Builder $query): Builder
    {
        $now = now()->format('Y-m-d H:i:s');

        return $this->applyOverlap(
            $query,
            $this->qualifyPivotColumn($this->startField),
            $this->qualifyPivotColumn($this->endField),
            $now,
            $now,
        );
    }

    /**
     * @template TBuilder of Builder<covariant Model>
     *
     * @param  TBuilder $query
     * @return TBuilder
     */
    private function applyOverlap(Builder $query, string $startColumn, string $endColumn, ?string $lower, ?string $upper): Builder
    {
        if ($upper !== null) {
            $query->where(fn (Builder $query) => $query->whereNull($startColumn)->orWhere($startColumn, '<=', $upper));
        }

        if ($lower !== null) {
            $query->where(fn (Builder $query) => $query->whereNull($endColumn)->orWhere($endColumn, '>=', $lower));
        }

        return $query;
    }

    protected function getTimeframeStartFilterQuery(Builder $query): Builder
    {
        return $query
            ->where($this->qualifyPivotColumn($this->startField), '>=', $this->getTimeframeStart())
            ->where($this->qualifyPivotColumn($this->startField), '<=', $this->getTimeframeEnd());
    }

    protected function getTimeframeEndFilterQuery(Builder $query): Builder
    {
        return $query
            ->where($this->qualifyPivotColumn($this->endField), '>=', $this->getTimeframeStart())
            ->where($this->qualifyPivotColumn($this->endField), '<=', $this->getTimeframeEnd());
    }

    /**
     * Rule::in() objects for the same reason as in SelectFilter: an 'in:a,b'
     * string cannot carry option values with commas, quotes or leading spaces.
     */
    protected function singleRules(): array
    {
        return [
            $this->queryName() . '.values' => Rule::in($this->options()),
        ];
    }

    protected function multiRules(): array
    {
        return [
            $this->queryName() . '.values' => 'array',
            $this->queryName() . '.values.*' => Rule::in($this->options()),
        ];
    }

    protected function getDateRule(): string
    {
        return match ($this->precision) {
            TimeframeFilterPrecision::DAY => 'date_format:' . config('model-filter.date_format'),
            TimeframeFilterPrecision::MONTH => 'date_format:' . config('model-filter.month_format'),
            TimeframeFilterPrecision::YEAR => 'numeric|min:1900',
        };
    }

    protected function qualifyPivotColumn(string $column): string
    {
        return $this->relation->qualifyPivotColumn($column);
    }

    protected function filterValues(): mixed
    {
        return $this->getValue()['values'] ?? null;
    }

    protected function getTimeframeFromOrigin(): Carbon
    {
        return $this->timeframeFilterMode()->needsDateValues()
            ? $this->parseInputDate($this->getValue()['from'] ?? null)
            : now();
    }

    protected function getTimeframeToOrigin(): Carbon
    {
        return $this->timeframeFilterMode()->needsDateValues()
            ? $this->parseInputDate($this->getValue()['to'] ?? null)
            : now();
    }

    protected function getTimeframeStart(): string
    {
        return match ($this->precision) {
            TimeframeFilterPrecision::DAY => $this->getTimeframeFromOrigin()->startOfDay()->format('Y-m-d H:i:s'),
            TimeframeFilterPrecision::MONTH => $this->getTimeframeFromOrigin()->startOfMonth()->format('Y-m-d H:i:s'),
            TimeframeFilterPrecision::YEAR => $this->getTimeframeFromOrigin()->startOfYear()->format('Y-m-d H:i:s'),
        };
    }

    protected function getTimeframeEnd(): string
    {
        return match ($this->precision) {
            TimeframeFilterPrecision::DAY => $this->getTimeframeToOrigin()->endOfDay()->format('Y-m-d H:i:s'),
            TimeframeFilterPrecision::MONTH => $this->getTimeframeToOrigin()->endOfMonth()->format('Y-m-d H:i:s'),
            TimeframeFilterPrecision::YEAR => $this->getTimeframeToOrigin()->endOfYear()->format('Y-m-d H:i:s'),
        };
    }

    protected function parseInputDate(?string $date): Carbon
    {
        return match ($this->precision) {
            TimeframeFilterPrecision::DAY, TimeframeFilterPrecision::MONTH => Carbon::parse($date),
            TimeframeFilterPrecision::YEAR => Carbon::create($date),
        };
    }

    protected function validateInputShape(Validator $validator): void
    {
        $attribute = $this->queryName();
        $value = $this->getValue();

        if ($this->values === []) {
            return;
        }

        if (! is_array($value)) {
            if (! $validator->errors()->has($attribute)) {
                $this->addInputShapeError($validator, $attribute);
            }

            return;
        }

        if ($value !== [] && array_is_list($value)) {
            $this->addInputShapeError($validator, $attribute);

            return;
        }

        foreach (['mode', 'from', 'to'] as $key) {
            if (array_key_exists($key, $value) && ! $this->isScalarInput($value[$key])) {
                $this->addInputShapeError($validator, $attribute.'.'.$key);
            }
        }

        if (! array_key_exists('values', $value) || is_null($value['values'])) {
            return;
        }

        $filterValues = $value['values'];

        if ($this->expectsListInput()) {
            if (! is_array($filterValues)) {
                $this->addInputShapeError($validator, $attribute.'.values');

                return;
            }

            foreach ($filterValues as $key => $item) {
                if (! $this->isScalarInput($item)) {
                    $this->addInputShapeError($validator, $attribute.'.values.'.$key);
                }
            }

            return;
        }

        if (is_array($filterValues)) {
            if (! $this->timeframeFilterMode()->isInverted()) {
                $this->addInputShapeError($validator, $attribute.'.values');

                return;
            }

            foreach ($filterValues as $key => $item) {
                if (! $this->isScalarInput($item)) {
                    $this->addInputShapeError($validator, $attribute.'.values.'.$key);
                }
            }

            return;
        }

        if (! $this->isScalarInput($filterValues)) {
            $this->addInputShapeError($validator, $attribute.'.values');
        }
    }
}
