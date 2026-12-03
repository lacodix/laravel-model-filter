<?php

namespace Lacodix\LaravelModelFilter\Filters;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Lacodix\LaravelModelFilter\Enums\FilterMode;
use Lacodix\LaravelModelFilter\Exceptions\InvalidArgumentException;

/**
 * @template TModel of Model
 *
 * @extends SingleFieldFilter<TModel>
 */
class NumericFilter extends SingleFieldFilter
{
    protected string $component = 'numeric';
    protected bool $reindexesArrayInput = true;

    protected int $min;
    protected int $max;

    /** @var float|'any'|null */
    private float|string|null $inputStep = null;

    /**
     * Configure the HTML number input without changing the filter's validation or SQL.
     */
    public function setStep(float|string|null $step): static
    {
        if ($step !== null && $step !== 'any' && (!is_float($step) || !is_finite($step) || $step <= 0)) {
            throw new InvalidArgumentException('A numeric filter step must be a positive finite number, "any", or null.');
        }

        $this->inputStep = $step;

        return $this;
    }

    /** @return float|'any'|null */
    public function getStep(): float|string|null
    {
        return $this->inputStep;
    }

    /**
     * @param  Builder<TModel> $query
     *
     * @return Builder<TModel>
     */
    public function applyFilter(Builder $query): Builder
    {
        return match ($this->mode) {
            FilterMode::LOWER => $query->where($this->getQualifiedField(), '<', $this->getValue()),
            FilterMode::LOWER_OR_EQUAL => $query->where($this->getQualifiedField(), '<=', $this->getValue()),
            FilterMode::GREATER => $query->where($this->getQualifiedField(), '>', $this->getValue()),
            FilterMode::GREATER_OR_EQUAL => $query->where($this->getQualifiedField(), '>=', $this->getValue()),
            FilterMode::BETWEEN => $query->where(
                fn (Builder $betweenQuery) => $betweenQuery
                    ->when(is_numeric($this->getValue()[0] ?? null), fn ($q) => $q->where($this->getQualifiedField(), '>=', $this->getValue()[0]))
                    ->when(is_numeric($this->getValue()[1] ?? null), fn ($q) => $q->where($this->getQualifiedField(), '<=', $this->getValue()[1]))
            ),
            FilterMode::BETWEEN_EXCLUSIVE => $query->where(
                fn (Builder $betweenQuery) => $betweenQuery
                    ->when(is_numeric($this->getValue()[0] ?? null), fn ($q) => $q->where($this->getQualifiedField(), '>', $this->getValue()[0]))
                    ->when(is_numeric($this->getValue()[1] ?? null), fn ($q) => $q->where($this->getQualifiedField(), '<', $this->getValue()[1]))
            ),
            FilterMode::NOT_BETWEEN => $query->where(
                fn (Builder $betweenQuery) => $betweenQuery
                    ->when(is_numeric($this->getValue()[0] ?? null), fn ($q) => $q->orWhere($this->getQualifiedField(), '<', $this->getValue()[0]))
                    ->when(is_numeric($this->getValue()[1] ?? null), fn ($q) => $q->orWhere($this->getQualifiedField(), '>', $this->getValue()[1]))
            ),
            FilterMode::NOT_BETWEEN_INCLUSIVE => $query->where(
                fn (Builder $betweenQuery) => $betweenQuery
                    ->when(is_numeric($this->getValue()[0] ?? null), fn ($q) => $q->orWhere($this->getQualifiedField(), '<=', $this->getValue()[0]))
                    ->when(is_numeric($this->getValue()[1] ?? null), fn ($q) => $q->orWhere($this->getQualifiedField(), '>=', $this->getValue()[1]))
            ),
            default => $query->where($this->getQualifiedField(), $this->getValue()),
        };
    }

    public function rules(): array
    {
        return match ($this->mode->needsMultipleValues()) {
            true => [
                $this->queryName() => 'required|array|size:2',
                $this->queryName() . '.*' => 'numeric' . $this->getMinRule() . $this->getMaxRule(),
            ],
            false => [
                $this->queryName() => 'required|numeric' . $this->getMinRule() . $this->getMaxRule(),
            ],
        };
    }

    public function getMin(): ?int
    {
        return $this->min ?? null;
    }

    public function getMax(): ?int
    {
        return $this->max ?? null;
    }

    protected function getMinRule(): string
    {
        return isset($this->min) ? '|min:' . $this->min : '';
    }

    protected function getMaxRule(): string
    {
        return isset($this->max) ? '|max:' . $this->max : '';
    }

    protected function expectsListInput(): bool
    {
        return $this->mode->needsMultipleValues();
    }
}
