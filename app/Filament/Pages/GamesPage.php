<?php

namespace App\Filament\Pages;

use App\Concerns\HandlesOneShotApiWrites;
use App\Concerns\ManagesCatalogStatus;
use App\Exceptions\GameApiException;
use App\Services\GameApiService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\ArrayRecord;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use UnitEnum;

/**
 * The Kadi API's games catalogue (`GET /games?status=all`): each game, its
 * launch URL, status and order, and its products. Admins (`games.manage`) edit
 * a game; a status change needs a reason. Viewing needs `games.view`.
 */
class GamesPage extends Page implements HasTable
{
    use HandlesOneShotApiWrites;
    use InteractsWithTable;
    use ManagesCatalogStatus;

    /**
     * api Game::STATUSES.
     *
     * @var array<string, string>
     */
    public const STATUSES = ['active' => 'Active', 'suspended' => 'Suspended', 'retired' => 'Retired'];

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-puzzle-piece';

    protected static ?string $navigationLabel = 'Games';

    protected static string|UnitEnum|null $navigationGroup = '🎰 Games';

    protected static ?int $navigationSort = 1;

    protected static ?string $slug = 'games/catalogue';

    protected ?string $heading = 'Games';

    protected ?string $subheading = 'Games on the Kadi API and the products players stake on.';

    protected string $view = 'filament.pages.games-page';

    public bool $apiError = false;

    public static function canAccess(): bool
    {
        return auth()->user()?->hasPermissionTo('games.view') ?? false;
    }

    public static function canManageGames(): bool
    {
        return auth()->user()?->hasPermissionTo('games.manage') ?? false;
    }

    public static function statusColor(?string $status): string
    {
        return match ($status) {
            'active' => 'success',
            'suspended' => 'warning',
            default => 'gray',
        };
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (?string $search): Collection => static::matching($this->fetchGames(), $search))
            ->columns([
                TextColumn::make('name')->weight('bold')->description(fn (array $record): string => $record['code']),
                TextColumn::make('status')->badge()
                    ->color(fn (?string $state): string => static::statusColor($state))
                    ->formatStateUsing(fn (?string $state): string => self::STATUSES[$state] ?? ucfirst((string) $state)),
                TextColumn::make('products')
                    ->state(fn (array $record): array => collect($record['products'] ?? [])->pluck('name')->filter()->values()->all())
                    ->listWithLineBreaks()
                    ->limitList(3)
                    ->expandableLimitedList()
                    ->placeholder('—'),
                TextColumn::make('launch_url')->label('Launch URL')->limit(40)->copyable()->placeholder('—'),
                TextColumn::make('sort_order')->label('Order')->alignEnd(),
            ])
            ->searchable()
            ->searchPlaceholder('Search game, URL or product')
            ->recordActions([$this->editGameAction(), $this->statusHistoryAction('game')])
            ->paginated(false)
            ->emptyStateHeading(fn (): string => $this->apiError ? 'Games unavailable' : 'No games')
            ->emptyStateDescription(fn (): ?string => $this->apiError ? 'KadiApi could not be reached. Refresh the page to try again.' : null);
    }

    /**
     * Games whose name, code or launch URL, or one of whose products' name or code, contains the search (any case).
     *
     * @param  Collection<string, array<string, mixed>>  $games
     * @return Collection<string, array<string, mixed>>
     */
    public static function matching(Collection $games, ?string $search): Collection
    {
        $search = Str::lower(trim((string) $search));

        if ($search === '') {
            return $games;
        }

        return $games->filter(fn (array $game): bool => collect([$game['name'] ?? null, $game['code'] ?? null, $game['launch_url'] ?? null])
            ->merge(collect($game['products'] ?? [])->flatMap(fn ($product): array => is_array($product) ? [$product['name'] ?? null, $product['code'] ?? null] : []))
            ->contains(fn ($value): bool => is_string($value) && str_contains(Str::lower($value), $search)));
    }

    /**
     * @return Collection<string, array<string, mixed>>
     */
    protected function fetchGames(): Collection
    {
        try {
            $games = app(GameApiService::class)->listGames();
            $this->apiError = false;
        } catch (GameApiException $e) {
            Log::warning('Games catalogue failed', ['error' => $e->getMessage()]);
            $this->apiError = true;

            return collect();
        }

        return collect($games)
            ->filter(fn ($game): bool => is_array($game) && isset($game['code']))
            ->mapWithKeys(fn (array $game): array => [$game['code'] => [...$game, ArrayRecord::getKeyName() => $game['code']]]);
    }

    protected function editGameAction(): Action
    {
        return Action::make('editGame')
            ->label('Edit')
            ->icon('heroicon-o-pencil-square')
            ->color('gray')
            ->visible(fn (): bool => static::canManageGames())
            ->modalHeading(fn (array $record): string => 'Edit '.$record['name'])
            ->modalDescription('Suspending or retiring a game stops new launches of it.')
            ->fillForm(fn (array $record): array => [
                'name' => $record['name'] ?? null,
                'launch_url' => $record['launch_url'] ?? null,
                'status' => $record['status'] ?? null,
                'current_status' => $record['status'] ?? null,
                'sort_order' => $record['sort_order'] ?? 0,
            ])
            ->schema([
                TextInput::make('name')->required()->maxLength(255),
                TextInput::make('launch_url')->label('Launch URL')->url()->required()->maxLength(255),
                TextInput::make('sort_order')->label('Order')->integer()->minValue(0)->required(),
                ...static::statusFields(self::STATUSES),
            ])
            ->action(function (array $record, array $data, Action $action): void {
                abort_unless(static::canManageGames(), 403);

                $payload = static::withStatusChange([
                    'name' => trim((string) $data['name']),
                    'launch_url' => trim((string) $data['launch_url']),
                    'sort_order' => (int) $data['sort_order'],
                ], $record, $data);
                $result = $this->sendOneShotWrite($action, fn (): array => app(GameApiService::class)->updateGame($record['code'], $payload), 'Game', 0, 'update:'.$record['code'], $payload, 'Could not save the game', [
                    'name' => 'name', 'launch_url' => 'launch_url', 'sort_order' => 'sort_order', 'status' => 'status', 'reason' => 'status_reason',
                ]);

                if ($result !== null) {
                    Notification::make()->title($payload['name'].' saved')->success()->send();
                    $this->afterOneShotWrite();
                }
            });
    }

    protected function afterOneShotWrite(): void
    {
        $this->flushCachedTableRecords();
    }
}
