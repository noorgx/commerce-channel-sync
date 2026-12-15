<?php

namespace App\Filament\Resources;

use App\Filament\Resources\SyncEventResource\Pages;
use App\Models\SyncEvent;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class SyncEventResource extends Resource
{
    protected static ?string $model = SyncEvent::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-bell-alert';

    protected static ?string $navigationLabel = 'Sync events';

    protected static ?int $navigationSort = 4;

    private const COLORS = ['drift' => 'warning', 'channel_edit' => 'info', 'oversold' => 'danger', 'push_rejected' => 'danger', 'unknown_sku' => 'gray'];

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('channel', 'variant'))
            ->columns([
                TextColumn::make('kind')->badge()->color(fn (string $state) => self::COLORS[$state] ?? 'gray'),
                TextColumn::make('channel.name')->placeholder('-'),
                TextColumn::make('variant.sku')->label('SKU')->fontFamily('mono')->placeholder('-'),
                TextColumn::make('message')->wrap(),
                TextColumn::make('created_at')->since()->sortable(),
            ])
            ->filters([SelectFilter::make('kind')->options(array_combine(array_keys(self::COLORS), array_keys(self::COLORS)))])
            ->defaultSort('id', 'desc');
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListSyncEvents::route('/')];
    }
}
