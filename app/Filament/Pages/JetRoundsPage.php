<?php

namespace App\Filament\Pages;

use App\Exceptions\GameApiException;
use App\Services\GameApiService;
use App\Support\ApiTablePaginator;
use App\Support\Format;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\ArrayRecord;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Log;
use UnitEnum;

/**
 * Jet Man rounds on the Kadi API (`GET /jet/admin/rounds`, 50 a page), newest
 * first, with their bets, stakes, payouts and GGR. Viewing needs `jet.view`.
 */
class JetRoundsPage extends Page implements HasTable
{
    use InteractsWithTable;

    /**
     * api JetRound statuses.
     *
     * @var array<string, string>
     */
    public const STATUSES = [
        'scheduled' => 'Scheduled',
        'betting' => 'Betting',
        'running' => 'Running',
        'crashed' => 'Crashed (settling)',
        'settled' => 'Settled',
        'voiding' => 'Voiding',
        'voided' => 'Voided',
    ];

    /**
     * Statuses the Kadi API still lets staff void.
     *
     * @var list<string>
     */
    public const VOIDABLE = ['scheduled', 'betting', 'running'];

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-rocket-launch';

    protected static ?string $navigationLabel = 'Jet rounds';

    protected static string|UnitEnum|null $navigationGroup = '🎰 Games';

    protected static ?int $navigationSort = 5;

    protected static ?string $slug = 'games/jet/rounds';

    protected ?string $heading = 'Jet rounds';

    protected ?string $subheading = 'Jet Man rounds, newest first. Amounts in KES; GGR is stakes less payouts.';

    protected string $view = 'filament.pages.games-page';

    public bool $apiError = false;

    public static function canAccess(): bool
    {
        return auth()->user()?->hasPermissionTo('jet.view') ?? false;
    }

    public static function statusColor(?string $status): string
    {
        return match ($status) {
            'settled' => 'success',
            'betting', 'running' => 'info',
            'crashed', 'voiding' => 'warning',
            'voided' => 'danger',
            default => 'gray',
        };
    }

    public static function statusLabel(?string $status): string
    {
        return self::STATUSES[$status] ?? ucfirst((string) $status);
    }

    public static function multiplier(int|float|string|null $value): string
    {
        return $value === null || $value === '' ? '—' : number_format((float) $value, 2).'×';
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (int|string $page): LengthAwarePaginator => ApiTablePaginator::fromReport($this->fetchRounds((int) $page)))
            ->columns([
                TextColumn::make('round_number')->label('Round')->formatStateUsing(fn ($state): string => '#'.$state)
                    ->description(fn (array $record): string => Format::dateTime($record['started_at'] ?? $record['betting_closes_at'] ?? null)),
                TextColumn::make('status')->badge()
                    ->color(fn (?string $state): string => static::statusColor($state))
                    ->formatStateUsing(fn (?string $state): string => static::statusLabel($state)),
                TextColumn::make('crash_multiplier')->label('Crashed at')->alignEnd()->formatStateUsing(fn ($state): string => static::multiplier($state))->placeholder('—'),
                TextColumn::make('bets_count')->label('Bets')->alignEnd()->numeric(),
                TextColumn::make('stakes')->alignEnd()->formatStateUsing(fn ($state): string => Format::money($state)),
                TextColumn::make('payouts')->alignEnd()->formatStateUsing(fn ($state): string => Format::money($state)),
                TextColumn::make('ggr')->label('GGR')->alignEnd()
                    ->state(fn (array $record): float => (float) ($record['stakes'] ?? 0) - (float) ($record['payouts'] ?? 0))
                    ->formatStateUsing(fn ($state): string => Format::money($state)),
            ])
            ->filters([
                SelectFilter::make('status')->options(self::STATUSES),
            ])
            ->recordUrl(fn (array $record): string => JetRoundDetailPage::getUrl(['round' => (int) $record['round_number']]))
            ->paginated([50])
            ->defaultPaginationPageOption(50)
            ->emptyStateHeading(fn (): string => $this->apiError ? 'Rounds unavailable' : 'No rounds')
            ->emptyStateDescription(fn (): ?string => $this->apiError ? 'KadiApi could not be reached. Refresh the page to try again.' : null)
            ->striped();
    }

    /**
     * @return array<string, mixed>
     */
    protected function fetchRounds(int $page): array
    {
        try {
            $data = app(GameApiService::class)->jetRounds([
                'status' => $this->tableFilters['status']['value'] ?? null,
                'page' => max(1, $page),
            ]);
            $this->apiError = false;
        } catch (GameApiException $e) {
            Log::warning('Jet rounds failed', ['error' => $e->getMessage()]);
            $this->apiError = true;

            return [];
        }

        $data['items'] = collect($data['items'] ?? [])
            ->filter(fn ($row): bool => is_array($row) && isset($row['round_number']))
            ->map(fn (array $row): array => [...$row, ArrayRecord::getKeyName() => (string) $row['round_number']])
            ->values()
            ->all();

        return $data;
    }
}
