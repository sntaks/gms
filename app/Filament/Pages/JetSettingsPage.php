<?php

namespace App\Filament\Pages;

use App\Concerns\HandlesOneShotApiWrites;
use App\Exceptions\GameApiException;
use App\Services\GameApiService;
use App\Support\Format;
use App\Support\StaffIdentity;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Log;
use Livewire\Attributes\Locked;
use UnitEnum;

/**
 * Jet Man engine settings on the Kadi API (`/jet/admin/settings`). Admins
 * (`jet.settings`) change the betting window, the pause between rounds and the
 * multiplier cap; they apply from the next round. The house edge and flight
 * curve are shown only: an RTP change is an owner decision and needs a deploy.
 */
class JetSettingsPage extends Page
{
    use HandlesOneShotApiWrites;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-adjustments-horizontal';

    protected static ?string $navigationLabel = 'Jet settings';

    protected static string|UnitEnum|null $navigationGroup = '🎰 Games';

    protected static ?int $navigationSort = 6;

    protected static ?string $slug = 'games/jet/settings';

    protected ?string $heading = 'Jet settings';

    protected ?string $subheading = 'Jet Man round timing and multiplier cap. Changes apply from the next round.';

    protected string $view = 'filament.pages.jet-settings-page';

    /**
     * @var array<string, mixed>
     */
    #[Locked]
    public array $settings = [];

    public bool $apiError = false;

    public static function canAccess(): bool
    {
        return JetRoundsPage::canAccess();
    }

    public static function canEdit(): bool
    {
        return auth()->user()?->hasPermissionTo('jet.settings') ?? false;
    }

    public function mount(): void
    {
        $this->loadSettings();
    }

    protected function loadSettings(): void
    {
        try {
            $this->settings = app(GameApiService::class)->jetSettings();
            $this->apiError = false;
        } catch (GameApiException $e) {
            Log::warning('Jet settings failed', ['error' => $e->getMessage()]);
            $this->apiError = true;
        }
    }

    protected function afterOneShotWrite(): void
    {
        $this->loadSettings();
    }

    public function settingsInfolist(Schema $schema): Schema
    {
        $settings = $this->settings;

        return $schema
            ->constantState([
                'betting_window_seconds' => ($settings['betting_window_seconds'] ?? '—').' s',
                'post_round_pause_seconds' => ($settings['post_round_pause_seconds'] ?? '—').' s',
                'max_multiplier' => JetRoundsPage::multiplier($settings['max_multiplier'] ?? null),
                'house_edge' => isset($settings['house_edge']) ? round((float) $settings['house_edge'] * 100, 2).'% (RTP '.round(100 - (float) $settings['house_edge'] * 100, 2).'%)' : '—',
                'acceleration_k' => $settings['acceleration_k'] ?? '—',
                'updated' => filled($settings['updated_at'] ?? null)
                    ? Format::dateTime($settings['updated_at']).' by '.($settings['updated_by'] ?? '?')
                    : 'Never changed from GMS (config defaults)',
            ])
            ->components([
                Section::make('Editable')
                    ->columns(['default' => 1, 'md' => 3])
                    ->schema([
                        TextEntry::make('betting_window_seconds')->label('Betting window'),
                        TextEntry::make('post_round_pause_seconds')->label('Pause after a round'),
                        TextEntry::make('max_multiplier')->label('Multiplier cap'),
                        TextEntry::make('updated')->label('Last change')->columnSpanFull(),
                    ]),
                Section::make('Read-only')
                    ->description('An RTP change is an owner decision and is made in the Kadi API config, not here.')
                    ->columns(['default' => 1, 'md' => 2])
                    ->schema([
                        TextEntry::make('house_edge')->label('House edge'),
                        TextEntry::make('acceleration_k')->label('Flight curve (acceleration k)'),
                    ]),
            ]);
    }

    /**
     * The form's values as the API's.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function settingsPayload(array $data): array
    {
        return [
            'betting_window_seconds' => (int) $data['betting_window_seconds'],
            'post_round_pause_seconds' => (int) $data['post_round_pause_seconds'],
            'max_multiplier' => round((float) $data['max_multiplier'], 2),
            'reason' => trim((string) $data['reason']),
            'admin_user' => StaffIdentity::adminUser(auth()->user()),
        ];
    }

    /**
     * @return array<int, Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('editSettings')
                ->label('Change settings')
                ->icon('heroicon-o-pencil-square')
                ->visible(fn (): bool => static::canEdit() && ! $this->apiError)
                ->modalHeading('Change Jet settings')
                ->modalDescription('They apply from the next round.')
                ->fillForm(fn (): array => [
                    'betting_window_seconds' => $this->settings['betting_window_seconds'] ?? null,
                    'post_round_pause_seconds' => $this->settings['post_round_pause_seconds'] ?? null,
                    'max_multiplier' => $this->settings['max_multiplier'] ?? null,
                ])
                ->schema([
                    TextInput::make('betting_window_seconds')->label('Betting window (seconds)')->integer()->minValue(5)->maxValue(120)->required(),
                    TextInput::make('post_round_pause_seconds')->label('Pause after a round (seconds)')->integer()->minValue(3)->maxValue(60)->required(),
                    TextInput::make('max_multiplier')->label('Multiplier cap')->numeric()->minValue(2)->maxValue(10000)->step(0.01)->required(),
                    Textarea::make('reason')->required()->maxLength(255)->rows(2),
                ])
                ->action(function (array $data, Action $action): void {
                    abort_unless(static::canEdit(), 403);

                    $payload = static::settingsPayload($data);
                    $result = $this->sendOneShotWrite($action, fn (): array => app(GameApiService::class)->updateJetSettings($payload), 'JetSettings', 1, 'update', $payload, 'Could not save the Jet settings', [
                        'betting_window_seconds' => 'betting_window_seconds', 'post_round_pause_seconds' => 'post_round_pause_seconds', 'max_multiplier' => 'max_multiplier', 'reason' => 'reason',
                    ]);

                    if ($result !== null) {
                        Notification::make()->title('Jet settings saved')->body('They apply from the next round.')->success()->send();
                        $this->afterOneShotWrite();
                    }
                }),
        ];
    }
}
