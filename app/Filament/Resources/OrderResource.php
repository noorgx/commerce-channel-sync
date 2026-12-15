<?php

namespace App\Filament\Resources;

use App\Filament\Resources\OrderResource\Pages;
use App\Models\ChannelOrder;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class OrderResource extends Resource
{
    protected static ?string $model = ChannelOrder::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-shopping-bag';

    protected static ?string $navigationLabel = 'Orders';

    protected static ?int $navigationSort = 3;

    public static function getNavigationBadge(): ?string
    {
        $n = ChannelOrder::where('oversold', true)->where('state', 'reserved')->count();

        return $n > 0 ? (string) $n : null;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('channel')->withSum('lines', 'quantity'))
            ->columns([
                TextColumn::make('channel.name')->badge()->color(fn (ChannelOrder $o) => ['shopify' => 'success', 'tiktok' => 'gray', 'amazon' => 'warning'][$o->channel->code] ?? 'gray'),
                TextColumn::make('external_id')->label('Order')->searchable()->fontFamily('mono'),
                TextColumn::make('state')->badge()->color(fn (string $state) => ['reserved' => 'info', 'shipped' => 'success', 'cancelled' => 'gray'][$state]),
                TextColumn::make('channel_status')->label('On the channel')->color('gray'),
                TextColumn::make('lines_sum_quantity')->label('Units'),
                IconColumn::make('oversold')->boolean()->trueColor('danger')->trueIcon('heroicon-o-exclamation-triangle')->falseIcon(''),
                TextColumn::make('placed_at')->since()->sortable(),
            ])
            ->filters([
                SelectFilter::make('channel')->relationship('channel', 'name'),
                SelectFilter::make('state')->options(['reserved' => 'Reserved', 'shipped' => 'Shipped', 'cancelled' => 'Cancelled']),
                TernaryFilter::make('oversold'),
            ])
            ->defaultSort('id', 'desc');
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListOrders::route('/')];
    }
}
