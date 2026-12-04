<?php

namespace App\Filament\Pages;

use App\Concerns\HandlesOneShotApiWrites;
use App\Exceptions\GameApiException;
use App\Services\GameApiService;
use App\Support\Format;
use App\Support\StaffIdentity;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Log;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;

/**
 * One Jet Man round (`GET /jet/admin/rounds/{number}`): totals, bets and, once
 * settled, the provably-fair proof (the server seed is revealed only then).
 * Admins (`jet.void`) void a round that has not crashed; open bets are refunded
 * and bets already cashed out keep their win. The Kadi API audits the void.
 */
class JetRoundDetailPage extends Page
{
    use HandlesOneShotApiWrites;

    public const VOID_WARNING = 'Open bets are refunded; bets already cashed out keep their win. Voiding cannot be undone.';

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $slug = 'games/jet/rounds/detail';

    protected string $view = 'filament.pages.jet-round-detail-page';

    #[Url]
    public ?int $round = null;

    /**
     * @var array<string, mixed>
     */
    #[Locked]
    public array $details = [];

    public bool $apiError = false;

    public static function canAccess(): bool
    {
        return JetRoundsPage::canAccess();
    }

    public static function canVoid(): bool
    {
        return auth()->user()?->hasPermissionTo('jet.void') ?? false;
    }

    public function mount(): void
    {
        abort_if($this->round === null, 404);

        $this->loadRound();
    }

    protected function loadRound(): void
    {
        try {
            $this->details = app(GameApiService::class)->jetRound((int) $this->round);
            $this->apiError = false;
        } catch (GameApiException $e) {
            abort_if($e->statusCode === 404, 404);
            Log::warning('Jet round failed', ['round' => $this->round, 'error' => $e->getMessage()]);
            $this->apiError = true;
        }
    }

    protected function afterOneShotWrite(): void
    {
        $this->loadRound();
    }

    public function isVoidable(): bool
    {
        return in_array($this->details['round']['status'] ?? null, JetRoundsPage::VOIDABLE, true);
    }

    public function getTitle(): string|Htmlable
    {
        return 'Jet round #'.$this->round;
    }

    /**
     * @return array<string, string>
     */
    public function getBreadcrumbs(): array
    {
        return [JetRoundsPage::getUrl() => 'Jet rounds', 'Round'];
    }

    public function roundInfolist(Schema $schema): Schema
    {
        $round = $this->details['round'] ?? [];
        $totals = $this->details['totals'] ?? [];
        $proof = is_array($round['proof'] ?? null) ? $round['proof'] : null;

        return $schema
            ->constantState([
                'status' => $round['status'] ?? null,
                'crash_multiplier' => JetRoundsPage::multiplier($round['crash_multiplier'] ?? null),
                'betting_closes_at' => Format::dateTime($round['betting_closes_at'] ?? null),
                'started_at' => Format::dateTime($round['started_at'] ?? null),
                'crashed_at' => Format::dateTime($round['crashed_at'] ?? null),
                'settled_at' => Format::dateTime($round['settled_at'] ?? null),
                'voided' => filled($round['voided_at'] ?? null)
                    ? Format::dateTime($round['voided_at']).' by '.($round['voided_by'] ?? '?').(filled($round['void_reason'] ?? null) ? ': '.$round['void_reason'] : '')
                    : null,
                'bets' => (string) ($totals['bets'] ?? 0),
                'winners' => (string) ($totals['winners'] ?? 0),
                'stakes' => Format::money($totals['stakes'] ?? 0),
                'payouts' => Format::money($totals['payouts'] ?? 0),
                'tax' => Format::money($totals['tax'] ?? 0),
                'net_payouts' => Format::money($totals['net_payouts'] ?? 0),
                'ggr' => Format::money((float) ($totals['stakes'] ?? 0) - (float) ($totals['payouts'] ?? 0)),
                'bet_lines' => collect($this->details['bets'] ?? [])->map(fn (array $bet): string => '#'.($bet['customer_id'] ?? '?')
                    .(filled($bet['display_name'] ?? null) ? ' '.$bet['display_name'] : '')
                    .' · stake '.Format::money($bet['stake'] ?? 0)
                    .(filled($bet['auto_cashout'] ?? null) ? ' · auto '.JetRoundsPage::multiplier($bet['auto_cashout']) : '')
                    .(filled($bet['cashout_multiplier'] ?? null) ? ' · out at '.JetRoundsPage::multiplier($bet['cashout_multiplier']) : '')
                    .' · paid '.Format::money($bet['payout'] ?? 0).' (tax '.Format::money($bet['tax'] ?? 0).')'
                    .' · '.($bet['status'] ?? '?')
                    .' · '.($bet['wager_reference'] ?? ''))->values()->all(),
                'server_seed_hash' => $round['server_seed_hash'] ?? null,
                'server_seed' => $round['server_seed'] ?? null,
                'client_seed' => $round['client_seed'] ?? null,
                'nonce' => isset($round['nonce']) ? (string) $round['nonce'] : null,
                'algorithm' => $proof['algorithm'] ?? null,
                'house_edge' => isset($proof['house_edge']) ? round((float) $proof['house_edge'] * 100, 2).'%' : null,
                'max_multiplier_cap' => isset($proof['max_multiplier_cap']) ? JetRoundsPage::multiplier($proof['max_multiplier_cap']) : null,
            ])
            ->components([
                Section::make()
                    ->columns(['default' => 1, 'md' => 4])
                    ->schema([
                        TextEntry::make('status')->badge()
                            ->color(fn (?string $state): string => JetRoundsPage::statusColor($state))
                            ->formatStateUsing(fn (?string $state): string => JetRoundsPage::statusLabel($state)),
                        TextEntry::make('crash_multiplier')->label('Crashed at')->weight('bold'),
                        TextEntry::make('betting_closes_at')->label('Betting closed'),
                        TextEntry::make('started_at')->label('Started'),
                        TextEntry::make('crashed_at')->label('Crashed'),
                        TextEntry::make('settled_at')->label('Settled'),
                        TextEntry::make('voided')->color('danger')->columnSpanFull()->visible(fn (): bool => filled($round['voided_at'] ?? null)),
                    ]),
                Section::make('Totals')
                    ->columns(['default' => 2, 'md' => 4])
                    ->schema([
                        TextEntry::make('bets'),
                        TextEntry::make('winners'),
                        TextEntry::make('stakes'),
                        TextEntry::make('payouts')->label('Payouts (gross)'),
                        TextEntry::make('tax')->label('Winnings tax'),
                        TextEntry::make('net_payouts')->label('Paid to players'),
                        TextEntry::make('ggr')->label('GGR')->weight('bold'),
                    ]),
                Section::make('Bets')->schema([TextEntry::make('bet_lines')->hiddenLabel()->listWithLineBreaks()->placeholder('No bets.')]),
                Section::make('Provably fair')
                    ->description('The server seed is revealed only after the round is settled.')
                    ->columns(['default' => 1, 'md' => 2])
                    ->schema([
                        TextEntry::make('server_seed_hash')->label('Server seed hash')->fontFamily('mono')->copyable()->columnSpanFull(),
                        TextEntry::make('server_seed')->label('Server seed')->fontFamily('mono')->copyable()->placeholder('Hidden until settled')->columnSpanFull(),
                        TextEntry::make('client_seed')->label('Client seed')->fontFamily('mono')->placeholder('Hidden until settled'),
                        TextEntry::make('nonce')->placeholder('Hidden until settled'),
                        TextEntry::make('algorithm')->placeholder('—'),
                        TextEntry::make('house_edge')->label('House edge')->placeholder('—'),
                        TextEntry::make('max_multiplier_cap')->label('Multiplier cap')->placeholder('—'),
                    ]),
            ]);
    }

    /**
     * @return array<int, Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('voidRound')
                ->label('Void round')
                ->icon('heroicon-o-no-symbol')
                ->color('danger')
                ->visible(fn (): bool => static::canVoid() && $this->isVoidable())
                ->modalHeading(fn (): string => 'Void '.$this->getTitle().'?')
                ->modalDescription(self::VOID_WARNING)
                ->modalSubmitActionLabel('Void round')
                ->schema([Textarea::make('reason')->required()->maxLength(255)->rows(2)])
                ->action(function (array $data, Action $action): void {
                    abort_unless(static::canVoid() && $this->isVoidable(), 403);

                    $number = (int) $this->round;
                    $payload = ['reason' => trim($data['reason']), 'admin_user' => StaffIdentity::adminUser(auth()->user())];
                    $result = $this->sendOneShotWrite($action, fn (): array => app(GameApiService::class)->voidJetRound($number, $payload), 'JetRound', $number, 'void', $payload, 'Could not void the round', ['reason' => 'reason']);

                    if ($result !== null) {
                        Notification::make()->title('Round voided')->body('Open bets have been refunded.')->success()->send();
                        $this->afterOneShotWrite();
                    }
                }),
        ];
    }
}
