<?php

namespace App\Filament\Widgets;

use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\DB;

class SyncOverview extends StatsOverviewWidget
{
    protected static ?int $sort = 1;

    protected ?string $pollingInterval = '5s';

    protected function getStats(): array
    {
        $since = now()->subDay();
        $owed = DB::table('channel_listings')->whereColumn('dirty_version', '>', 'pushed_version')->count();
        $oversold = DB::table('channel_orders')->where('oversold', true)->where('created_at', '>=', $since)->count();
        $drift = DB::table('sync_events')->where('kind', 'drift')->where('created_at', '>=', $since)->count();
        $dead = DB::table('failed_jobs')->count();
        $inbox = DB::table('inbox')->whereNull('processed_at')->count();

        return [
            Stat::make('Orders, 24 h', (string) DB::table('channel_orders')->where('created_at', '>=', $since)->count())
                ->description(DB::table('stock_levels')->sum('reserved').' units reserved now'),
            Stat::make('Pushes owed', (string) $owed)->description('listings a channel has not caught up with')->color($owed > 0 ? 'warning' : 'success'),
            Stat::make('Webhooks waiting', (string) $inbox)->color($inbox > 0 ? 'warning' : 'success'),
            Stat::make('Oversold, 24 h', (string) $oversold)->color($oversold > 0 ? 'danger' : 'success'),
            Stat::make('Channel drift, 24 h', (string) $drift)->description('edits made on a channel')->color($drift > 0 ? 'warning' : 'gray'),
            Stat::make('Dead letters', (string) $dead)->color($dead > 0 ? 'danger' : 'success'),
        ];
    }
}
