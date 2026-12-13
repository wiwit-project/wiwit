<?php

namespace App\Filament\Resources\Transactions\Pages;

use App\Filament\Resources\Transactions\TransactionResource;
use App\Support\ForeignAmountResolver;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageTransactions extends ManageRecords
{
    protected static string $resource = TransactionResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->mutateDataUsing(function (array $data): array {
                    // Set the user_id when saving a new category
                    $data['user_id'] = auth()->id();

                    return [...$data, ...app(ForeignAmountResolver::class)->resolve(auth()->user(), $data)];
                }),
        ];
    }

    public function removeTagFilter(int $tagId): void
    {
        $selectedTagIds = $this->tableFilters['tags']['values'] ?? [];

        $this->tableFilters['tags']['values'] = array_values(array_filter(
            $selectedTagIds,
            fn (int|string $selectedTagId): bool => (int) $selectedTagId !== $tagId,
        ));

        // Sync the deferred filter form and reset pagination
        $this->updatedTableFilters();
    }
}
