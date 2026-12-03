---
title: Numeric Filter
weight: 6
---

## Create the filter

```bash
php artisan make:filter TestNumericFilter -t numeric -f fieldname
```

this creates a filter class that extends NumericFilter

```php
<?php

namespace App\Models\Filters;

use Lacodix\LaravelModelFilter\Filters\NumericFilter;

class TestNumericFilter extends NumericFilter
{
    protected string $field = 'fieldname';
}
```

A fieldname must be set, this will apply a where query to the model-query
where fieldname equals the given value.

You can also use dot-notation for JSON fields, which will be converted to arrow-fields (e.g. `meta->field`).

## Filter Modes

Default mode is EQUAL

Change filter mode:

```php
<?php

namespace App\Models\Filters;

use Lacodix\LaravelModelFilter\Enums\FilterMode;
use Lacodix\LaravelModelFilter\Filters\NumericFilter;

class TestNumericFilter extends NumericFilter
{
    public FilterMode $mode = FilterMode::LOWER;

    protected string $field = 'fieldname';
}
```

Allowed modes are
- FilterMode::LOWER
- FilterMode::GREATER
- FilterMode::LOWER_OR_EQUAL
- FilterMode::GREATER_OR_EQUAL
- FilterMode::EQUAL (default)
- FilterMode::BETWEEN
- FilterMode::BETWEEN_EXCLUSIVE
- FilterMode::NOT_BETWEEN
- FilterMode::NOT_BETWEEN_INCLUSIVE

## Modes with two values

For using between and not between filters you have to provide two values to the filter. You can 
omit one of the values, if it shall not be applied. You can offer a between filter and
only fill in the first or second value to get behaviour like a lower or greater filter. 

For providing multiple values use the following query parameters

```
# For FilterMode::BETWEEN
# finds all between 100 and 1000
https://.../posts?test_numeric_filter[]=100&test_date_filter[]=1000
https://.../posts?test_numeric_filter[0]=100&test_date_filter[1]=1000

# finds all greater or equal than 100
https://.../posts?test_date_filter[0]=100&test_date_filter[1]=

# finds all smaller or equal than 1000
https://.../posts?test_date_filter[0]=&test_date_filter[1]=1000
```

or programmatically

```php
Post::filter(['test_numeric_filter' => [100, 1000]])->get();
Post::filter(['test_numeric_filter' => ['', 1000]])->get();
```

FilterMode::BETWEEN will include both values, FilterMode::BETWEEN_EXCLUSIVE will exclude both values.

FilterMode::NOT_BETWEEN will also exclude posts, that have one of the both values in the selected field,

FilterMode::NOT_BETWEEN_INCLUSIVE will include posts that have these values.

## Input step

Use `setStep()` to set the HTML `step` on the built-in numeric editor, for a
single value or on both inputs of a range:

```php
(new NumericFilter('price'))
    ->setQueryName('price')
    ->setMode(FilterMode::BETWEEN)
    ->setStep(0.01);
```

Pass a positive finite number for an increment or `'any'` to allow arbitrary
decimal input. With no step configured (or `setStep(null)`), the editor omits
the attribute and the browser uses its default step of 1. This option only
configures the number inputs; it does not round values, add a server-side
validation rule, or alter the query. A published numeric Blade view must render
`getStep()` on its inputs to pick up the setting.

## Presets

Instead of typing values by hand, a numeric filter can offer pre-configured values -
like "up to 18" next to a free from/to input. See [Filter Presets](../advanced-usage/filter-presets.md).

```php
(new NumericFilter('age'))
    ->setMode(FilterMode::BETWEEN)
    ->setPresets([
        ['label' => 'Up to 18', 'values' => ['', 18]],
        ['label' => '19 and older', 'values' => [19, '']],
    ]);
```
