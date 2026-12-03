<?php

declare(strict_types=1);

namespace App\Models\Builder\User;

use App\Enums\UserActiveFilter;
use App\Enums\UserCriteria;
use App\Models\Builder\User\Filters\ActiveFilter;
use App\Models\User;
use App\QueryBuilders\UserQueryBuilder as CustomUserQueryBuilder;
use Illuminate\Http\Request;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;
use Webmozart\Assert\Assert;

readonly class UserQueryBuilder
{
    public static function make(?Request $request = null): CustomUserQueryBuilder
    {
        $builder = QueryBuilder::for(User::class, $request)
            ->allowedFilters(
                AllowedFilter::custom(UserCriteria::ACTIVE->value, new ActiveFilter())
                    ->default(UserActiveFilter::ACTIVE->value),
            )
            ->defaultSort('name', 'id')
            ->getEloquentBuilder();

        Assert::isInstanceOf($builder, CustomUserQueryBuilder::class);

        return $builder;
    }
}
