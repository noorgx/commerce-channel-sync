<?php

namespace App\Filament\Resources;

use App\Domain\Inventory\StockLedger;
use App\Filament\Resources\StockResource\Pages;
use App\Models\StockLevel;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class StockResource extends Resource
{
    protected static ?string $model = StockLevel::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-cube';

    protected static ?string $navigationLabel = 'Stock';

    protected static ?int $navigationSort = 2;

    public static function table(Table $table): Table
    {
        $channel = fn (string $code) => TextColumn::make($code)->label(ucfirst($code === 'tiktok' ? 'TikTok' : $code))
            ->state(function (StockLevel $s) use ($code) {
                $l = $s->variant->listings->first(fn ($l) => $l->channel->code === $code);

                return $l === null ? '-' : ($l->last_pushed_qty ?? '?').($l->dirty_version > $l->pushed_version ? ' (sending)' : '');
            });

        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('variant.product', 'variant.listings.channel'))
            ->columns([
                TextColumn::make('variant.sku')->label('SKU')->searchable()->sortable()->fontFamily('mono'),
                TextColumn::make('variant.product.title')->label('Product')->limit(28),
                TextColumn::make('on_hand')->numeric()->sortable(),
                TextColumn::make('reserved')->numeric()->sortable(),
                TextColumn::make('available')->state(fn (StockLevel $s) => $s->available())->numeric()->weight('medium')
                    ->color(fn (int $state) => $state <= 5 ? 'danger' : null),
                $channel('shopify'), $channel('tiktok'), $channel('amazon'),
                TextColumn::make('updated_at')->since()->sortable()->label('Changed'),
            ])
            ->recordActions([
                Action::make('count')->label('Set count')->icon('heroicon-o-pencil-square')
                    ->schema([TextInput::make('on_hand')->numeric()->required()->minValue(0)->label('Counted on hand')])
                    ->fillForm(fn (StockLevel $record) => ['on_hand' => $record->on_hand])
                    ->action(function (StockLevel $record, array $data) {
                        try {
                            app(StockLedger::class)->setOnHand($record->variant_id, (int) $data['on_hand'], 'admin:'.auth()->id());
                            Notification::make()->title('Count saved; channels will be updated')->success()->send();
                        } catch (\DomainException $e) {
                            Notification::make()->title($e->getMessage())->danger()->send();
                        }
                    }),
            ])
            ->defaultSort('updated_at', 'desc');
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListStock::route('/')];
    }
}
