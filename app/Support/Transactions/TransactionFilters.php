<?php

namespace App\Support\Transactions;

use App\Enums\TransactionType;
use App\Models\Transaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rule;

/**
 * Shared validation and query filters for transaction listings and exports.
 */
class TransactionFilters
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public static function rules(int $userId): array
    {
        return [
            'type' => ['sometimes', Rule::enum(TransactionType::class)],
            'category_id' => ['sometimes', 'integer', Rule::exists('categories', 'id')->where('user_id', $userId)],
            'tag_ids' => ['sometimes', 'bail', 'array', 'list', 'min:1', Rule::exists('tags', 'id')->where('user_id', $userId)],
            'tag_ids.*' => ['required', 'integer', 'distinct'],
            'date_from' => ['sometimes', 'date_format:Y-m-d'],
            'date_to' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:date_from'],
        ];
    }

    /**
     * @param  Builder<Transaction>  $query
     * @param  array{type?: string, category_id?: int, tag_ids?: list<int>, date_from?: string, date_to?: string}  $filters
     * @return Builder<Transaction>
     */
    public static function apply(Builder $query, array $filters): Builder
    {
        return $query
            ->when(isset($filters['type']), fn (Builder $query): Builder => $query->ofType(TransactionType::from($filters['type'])))
            ->when(isset($filters['category_id']), fn (Builder $query): Builder => $query->where('category_id', $filters['category_id']))
            ->when(isset($filters['tag_ids']), fn (Builder $query): Builder => $query->whereHas(
                'tags',
                fn (Builder $tags): Builder => $tags->whereIn('tags.id', $filters['tag_ids']),
            ))
            ->when(isset($filters['date_from']), fn (Builder $query): Builder => $query->whereDate('transaction_date', '>=', $filters['date_from']))
            ->when(isset($filters['date_to']), fn (Builder $query): Builder => $query->whereDate('transaction_date', '<=', $filters['date_to']));
    }
}
