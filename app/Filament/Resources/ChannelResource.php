<?php

namespace App\Filament\Resources;

use App\Domain\Sync\PushScheduler;
use App\Filament\Resources\ChannelResource\Pages;
use App\Models\Channel;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class ChannelResource extends Resource
{
    protected static ?string $model = Channel::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-building-storefront';

    protected static ?int $navigationSort = 1;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('What this channel may sell')->columns(3)->schema([
                Toggle::make('enabled')->helperText('Off: no pushes, orders still recorded'),
                TextInput::make('buffer')->numeric()->minValue(0)->suffix('units')->helperText('Held back from this channel'),
                TextInput::make('allocation_pct')->label('Share of free stock')->numeric()->minValue(0)->maxValue(100)->suffix('%'),
            ]),
            Section::make('When stock is edited on the channel')->schema([
                Select::make('conflict_rule')->required()
                    ->options(fn (?Channel $record) => $record?->code === 'tiktok'
                        ? ['ledger_wins' => 'Put the warehouse value back', 'channel_adjusts_ledger' => 'Apply the edit to the warehouse']
                        : ['ledger_wins' => 'Put the warehouse value back'])
                    ->helperText('Only TikTok Shop says why stock changed (trigger_source), so only TikTok edits can be applied to the warehouse.'),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->weight('medium'),
                IconColumn::make('enabled')->boolean(),
                TextColumn::make('conflict_rule')->label('Channel edits')->badge()
                    ->formatStateUsing(fn (string $state) => $state === 'ledger_wins' ? 'put back' : 'applied')
                    ->color(fn (string $state) => $state === 'ledger_wins' ? 'gray' : 'info'),
                TextColumn::make('buffer')->suffix(' units'),
                TextColumn::make('allocation_pct')->label('Share')->suffix('%'),
                TextColumn::make('listings_count')->counts('listings')->label('Listings'),
                TextColumn::make('owed')->label('Pushes owed')->state(fn (Channel $c) => $c->listings()->whereColumn('dirty_version', '>', 'pushed_version')->count())
                    ->badge()->color(fn (int $state) => $state > 0 ? 'warning' : 'success'),
                TextColumn::make('poll_cursor')->label('Last Amazon poll')->since()->placeholder('webhooks'),
            ])
            ->recordActions([
                EditAction::make(),
                Action::make('resync')->label('Resync all')->icon('heroicon-o-arrow-path')->requiresConfirmation()
                    ->modalDescription('Send this channel the current quantity of every listing.')
                    ->action(function (Channel $record) {
                        $record->listings()->pluck('id')->each(fn (int $id) => app(PushScheduler::class)->force($id));
                        Notification::make()->title('Every listing queued')->success()->send();
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListChannels::route('/'), 'edit' => Pages\EditChannel::route('/{record}/edit')];
    }
}
