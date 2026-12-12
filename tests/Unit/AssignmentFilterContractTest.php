<?php

use Illuminate\Database\Eloquent\Builder;
use Lacodix\LaravelModelFilter\Enums\TimeframeFilterPrecision;
use Lacodix\LaravelModelFilter\Exceptions\InvalidArgumentException;
use Lacodix\LaravelModelFilter\Filters\BelongsToManyFilter;
use Tests\Filters\TagTimeframeFilter;
use Tests\Models\Post;
use Tests\Models\Shape\ShapeTag;
use Tests\Models\Tag;

it('exposes configured target columns and discovers the model from the options query', function () {
    $tag = Tag::factory()->create(['title' => 'Visible']);
    Tag::factory()->create(['title' => 'Hidden']);

    $filter = (new class('tags') extends BelongsToManyFilter {
        public function relationQuery(): Builder
        {
            return Tag::query()->where('title', 'Visible');
        }

        public function mapTitle(string $title): string
        {
            return strtoupper($title);
        }
    })->setRelationModel(ShapeTag::class)->setIdColumn('title')->setTitleColumn('id');

    expect($filter->getField())->toBe('tags')
        ->and($filter->relationKeyColumn())->toBe('title')
        ->and($filter->relationTitleColumn())->toBe('id')
        ->and($filter->relationModel())->toBe(Tag::class)
        ->and($filter->relationQuery()->pluck('title')->all())->toBe(['Visible']);

    $filter->setIdColumn('id')->setTitleColumn('title');

    expect($filter->options())->toBe(['VISIBLE' => $tag->id]);
});

it('reports invalid target model configuration through the package exception', function (?string $model) {
    $filter = BelongsToManyFilter::make('tags');

    if ($model !== null) {
        $filter->setRelationModel($model);
    }

    expect(fn () => $filter->relationModel())->toThrow(InvalidArgumentException::class);
})->with([null, 'MissingModel', stdClass::class]);

it('adds an inclusive overlap predicate to assignment rows with explicit bounds', function (?string $lower, ?string $upper, array $expected) {
    $post = Post::factory()->create();
    $assignments = [
        'before' => [null, '2024-01-09'],
        'ends_on_lower' => [null, '2024-01-10'],
        'starts_on_upper' => ['2024-01-20', null],
        'after' => ['2024-01-21', null],
        'unbounded' => [null, null],
        'excluded' => [null, null],
    ];

    foreach ($assignments as $title => [$start, $end]) {
        $post->tags()->attach(Tag::factory()->create(['title' => $title]), ['start' => $start, 'end' => $end]);
    }

    $filter = (new class extends TagTimeframeFilter {
        protected string $startField = 'post_tag.start';
    })->setPrecision(TimeframeFilterPrecision::DAY);

    $relation = $post->tags();
    $query = $relation->getQuery()->where('tags.title', '!=', 'excluded')->orderBy('tags.title');

    expect($filter->timeframePivotColumns())->toBe(['start' => 'start', 'end' => 'end'])
        ->and($filter->timeframePrecision())->toBe(TimeframeFilterPrecision::DAY)
        ->and($filter->constrainOverlap($query, $relation, $lower, $upper))->toBe($query)
        ->and($query->pluck('tags.title')->all())->toBe($expected);
})->with([
    'bounded' => ['2024-01-10', '2024-01-20', ['ends_on_lower', 'starts_on_upper', 'unbounded']],
    'open lower' => [null, '2024-01-20', ['before', 'ends_on_lower', 'starts_on_upper', 'unbounded']],
    'open upper' => ['2024-01-10', null, ['after', 'ends_on_lower', 'starts_on_upper', 'unbounded']],
    'no bounds' => [null, null, ['after', 'before', 'ends_on_lower', 'starts_on_upper', 'unbounded']],
    'host controls window order' => ['2024-01-20', '2024-01-10', ['unbounded']],
]);

it('preserves the date boundary and pivot qualification hooks for model filtering', function () {
    $tag = Tag::factory()->create();
    $filter = new class extends TagTimeframeFilter {
        protected function getTimeframeStart(): string
        {
            return '2024-01-10';
        }

        protected function getTimeframeEnd(): string
        {
            return '2024-01-20';
        }

        protected function qualifyPivotColumn(string $column): string
        {
            return parent::qualifyPivotColumn($column === 'start' ? 'end' : 'start');
        }
    };

    $filter->populate(['mode' => 'current', 'values' => $tag->id]);
    $query = $filter->apply(Post::query());

    expect($query->toSql())->toContain('("post_tag"."end" is null or "post_tag"."end" <= ?)')
        ->toContain('("post_tag"."start" is null or "post_tag"."start" >= ?)')
        ->and($query->getBindings())->toBe([$tag->id, '2024-01-20', '2024-01-10']);
});

it('uses the same custom pivot mapping for the assignment predicate', function () {
    $post = Post::factory()->create();
    $active = Tag::factory()->create();
    $expired = Tag::factory()->create();
    $post->tags()->attach($active, ['start' => null, 'end' => '2024-01-10']);
    $post->tags()->attach($expired, ['start' => null, 'end' => '2024-01-09']);

    $filter = new class extends TagTimeframeFilter {
        protected string $startField = 'post_tag.start';

        protected string $endField = 'post_tag.end';

        protected function qualifyPivotColumn(string $column): string
        {
            return parent::qualifyPivotColumn($column === $this->startField ? 'end' : 'start');
        }
    };

    $relation = $post->tags();
    $query = $relation->getQuery();
    $filter->constrainOverlap($query, $relation, null, '2024-01-09');

    expect($query->pluck('tags.id')->all())->toBe([$expired->id]);
});

it('requires assignment alternatives to be nested before applying a window', function () {
    $post = Post::factory()->create();
    $tag = Tag::factory()->create();
    $post->tags()->attach($tag, ['start' => null, 'end' => '2024-01-10']);
    $filter = new TagTimeframeFilter;
    $relation = $post->tags();
    $query = $relation->getQuery();
    $query->where('tags.id', $tag->id)->orWhere('tags.id', null);
    $bindings = $query->getBindings();

    expect(fn () => $filter->constrainOverlap($query, $relation, '2024-01-20', null))
        ->toThrow(InvalidArgumentException::class, 'Group assignment alternatives');
    expect($query->getBindings())->toBe($bindings);

    $grouped = $post->tags();
    $groupedQuery = $grouped->getQuery()->where(fn (Builder $query) => $query
        ->where('tags.id', $tag->id)->orWhere('tags.id', null));

    expect($filter->constrainOverlap($groupedQuery, $grouped, '2024-01-10', null)
        ->pluck('tags.id')->all())->toBe([$tag->id]);
    expect($filter->constrainOverlap($groupedQuery, $grouped, '2024-01-20', null)
        ->pluck('tags.id')->all())->toBe([]);
});
