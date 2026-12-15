<?php

namespace App\Filament\Resources;

use App\Filament\Resources\FailedJobResource\Pages;
use App\Models\FailedJob;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Artisan;
use UnitEnum;

/** Dead letters: jobs that used up their retries. Retry puts one back on its queue. */
class FailedJobResource extends Resource
{
    protected static ?string $model = FailedJob::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-archive-box-x-mark';

    protected static string|UnitEnum|null $navigationGroup = 'System';

    protected static ?string $navigationLabel = 'Dead letters';

    public static function getNavigationBadge(): ?string
    {
        $n = FailedJob::count();

        return $n > 0 ? (string) $n : null;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('job')->state(fn (FailedJob $j) => class_basename(json_decode($j->payload, true)['displayName'] ?? '?'))->badge(),
                TextColumn::make('queue'),
                TextColumn::make('exception')->formatStateUsing(fn (string $state) => strtok($state, "\n"))->limit(80)->wrap(),
                TextColumn::make('failed_at')->since()->sortable(),
            ])
            ->recordActions([
                Action::make('retry')->icon('heroicon-o-arrow-path')->requiresConfirmation()
                    ->action(function (FailedJob $record) {
                        Artisan::call('queue:retry', ['id' => [$record->uuid]]);
                        Notification::make()->title('Queued again')->success()->send();
                    }),
            ])
            ->defaultSort('failed_at', 'desc');
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListFailedJobs::route('/')];
    }
}
