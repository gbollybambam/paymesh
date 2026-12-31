<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

class PublicIdCursorPaginator
{
    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  callable(TModel): array<string, mixed>  $serialize
     */
    public function response(
        Builder $query,
        Request $request,
        int $limit,
        ?string $startingAfter,
        ?string $endingBefore,
        callable $serialize,
    ): JsonResponse {
        $table = $query->getModel()->getTable();
        $cursorId = $startingAfter ?? $endingBefore;
        $cursorDirection = $startingAfter !== null ? 'starting_after' : 'ending_before';
        $ascending = $endingBefore !== null;

        if ($cursorId !== null) {
            $cursor = (clone $query)
                ->where($table.'.public_id', $cursorId)
                ->first([$table.'.public_id', $table.'.created_at']);

            if ($cursor === null) {
                throw ValidationException::withMessages([
                    $cursorDirection => ['The pagination cursor is invalid.'],
                ]);
            }

            /** @var Carbon $cursorCreatedAt */
            $cursorCreatedAt = $cursor->getAttribute('created_at');
            /** @var string $cursorPublicId */
            $cursorPublicId = $cursor->getAttribute('public_id');
            $operator = $ascending ? '>' : '<';
            $query->where(function (Builder $builder) use ($table, $cursorCreatedAt, $cursorPublicId, $operator): void {
                $builder->where($table.'.created_at', $operator, $cursorCreatedAt)
                    ->orWhere(function (Builder $tieBreaker) use ($table, $cursorCreatedAt, $cursorPublicId, $operator): void {
                        $tieBreaker->where($table.'.created_at', '=', $cursorCreatedAt)
                            ->where($table.'.public_id', $operator, $cursorPublicId);
                    });
            });
        }

        $direction = $ascending ? 'asc' : 'desc';
        $items = $query
            ->orderBy($table.'.created_at', $direction)
            ->orderBy($table.'.public_id', $direction)
            ->limit($limit + 1)
            ->get();
        $hasMore = $items->count() > $limit;
        $items = $items->take($limit)->values();

        if ($ascending) {
            $items = $items->reverse()->values();
        }

        return response()->json([
            'object' => 'list',
            'data' => $items->map($serialize)->all(),
            'has_more' => $hasMore,
        ]);
    }
}
