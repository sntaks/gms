<?php

use App\Filament\Pages\JetRoundDetailPage;
use App\Filament\Pages\JetRoundsPage;
use App\Filament\Pages\JetSettingsPage;
use Filament\Notifications\Notification;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

const JET_API = 'https://game-api.test';

beforeEach(function (): void {
    $this->artisan('db:seed', ['--class' => 'RoleSeeder']);
    config([
        'services.game_api.url' => JET_API,
        'services.game_api.key' => 'test-api-key',
    ]);
    Cache::flush();
    Http::preventStrayRequests();
});

/**
 * @param  array<string, mixed>  $settings
 */
function jetSettingsResponse(array $settings = []): array
{
    return ['success' => true, 'data' => [
        'house_edge' => '0.0300', 'betting_window_seconds' => 10, 'post_round_pause_seconds' => 4, 'max_multiplier' => '1000.00',
        'acceleration_k' => '0.00006', 'updated_by' => null, 'updated_at' => null, ...$settings,
    ]];
}

/**
 * @param  array<string, mixed>  $round
 */
function jetRoundResponse(array $round = []): array
{
    return ['success' => true, 'data' => [
        'round' => ['round_number' => 812, 'status' => 'settled', 'server_seed_hash' => 'hash812', 'crash_multiplier' => '2.47', 'server_seed' => 'seed812', 'client_seed' => 'client812', 'nonce' => 812,
            'proof' => ['algorithm' => 'hmac_sha256', 'house_edge' => '0.0300', 'max_multiplier_cap' => '1000.00'], 'voided_at' => null, ...$round],
        'totals' => ['bets' => 2, 'stakes' => '150.00', 'winners' => 1, 'payouts' => '200.00', 'tax' => '40.00', 'net_payouts' => '160.00'],
        'bets' => [['id' => 1, 'customer_id' => 5501, 'display_name' => 'Ke***', 'wager_reference' => 'jet-812-1', 'stake' => '100.00', 'auto_cashout' => null, 'cap_multiplier' => null, 'cashout_multiplier' => '2.00', 'payout' => '200.00', 'tax' => '40.00', 'net_payout' => '160.00', 'status' => 'won']],
    ]];
}

it('saves the Jet settings once with the reason and the staff member', function (): void {
    $admin = signInWithRole('admin', ['name' => 'Amina Admin']);
    Http::fake([JET_API.'/jet/admin/settings' => Http::sequence()
        ->push(jetSettingsResponse())
        ->push(jetSettingsResponse(['betting_window_seconds' => 15]))
        ->push(jetSettingsResponse(['betting_window_seconds' => 15])),
    ]);

    Livewire::test(JetSettingsPage::class)
        ->assertSee('3% (RTP 97%)')
        ->callAction('editSettings', data: ['betting_window_seconds' => 15, 'reason' => 'Longer betting at peak hours'])
        ->assertHasNoActionErrors()
        ->assertNotified('Jet settings saved');

    Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT'
        && $request->data() === ['betting_window_seconds' => 15, 'post_round_pause_seconds' => 4, 'max_multiplier' => 1000.0, 'reason' => 'Longer betting at peak hours', 'admin_user' => "Amina Admin (GMS #{$admin->id})"]
        && ! array_key_exists('house_edge', $request->data()));
});

it('refuses Jet settings outside the Kadi API\'s bounds without calling it', function (array $data, string $field): void {
    signInWithRole('admin');
    Http::fake([JET_API.'/jet/admin/settings' => Http::response(jetSettingsResponse())]);

    Livewire::test(JetSettingsPage::class)
        ->callAction('editSettings', data: ['reason' => 'Tuning', ...$data])
        ->assertHasActionErrors([$field]);

    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'PUT');
})->with([
    'betting window too short' => [['betting_window_seconds' => 4], 'betting_window_seconds'],
    'pause too long' => [['post_round_pause_seconds' => 61], 'post_round_pause_seconds'],
    'cap below 2' => [['max_multiplier' => 1.5], 'max_multiplier'],
    'no reason' => [['reason' => ''], 'reason'],
]);

it('never resends Jet settings after a timeout and says the outcome is unknown', function (): void {
    signInWithRole('admin');
    Http::fake(function (Request $request) {
        return $request->method() === 'PUT' ? Http::failedConnection() : Http::response(jetSettingsResponse());
    });

    Livewire::test(JetSettingsPage::class)
        ->callAction('editSettings', data: ['betting_window_seconds' => 20, 'reason' => 'Tuning'])
        ->assertNotified('Not confirmed');

    expect(collect(Http::recorded())->filter(fn (array $pair): bool => $pair[0]->method() === 'PUT'))->toHaveCount(1);
});

it('keeps Jet settings read-only for managers and finance', function (string $role): void {
    signInWithRole($role);
    Http::fake([JET_API.'/jet/admin/settings' => Http::response(jetSettingsResponse())]);

    Livewire::test(JetSettingsPage::class)->assertActionHidden('editSettings');
})->with(['manager', 'finance']);

it('lists rounds with their GGR', function (): void {
    signInWithRole('finance');
    Http::fake([JET_API.'/jet/admin/rounds*' => Http::response(['success' => true, 'data' => [
        'items' => [['round_number' => 812, 'status' => 'settled', 'crash_multiplier' => '2.47', 'started_at' => '2026-12-04T09:00:00+00:00', 'bets_count' => 2, 'stakes' => '150.00', 'payouts' => '200.00']],
        'pagination' => ['page' => 1, 'per_page' => 50, 'total' => 1, 'last_page' => 1],
    ]])]);

    Livewire::test(JetRoundsPage::class)
        ->assertSee('#812')
        ->assertSee('2.47×')
        ->assertSee('KES -50.00');
});

it('voids an unsettled round once with the reason and the staff member', function (): void {
    $admin = signInWithRole('admin', ['name' => 'Amina Admin']);
    Http::fake([
        JET_API.'/jet/admin/rounds/812/void' => Http::response(['success' => true, 'data' => ['round_number' => 812, 'status' => 'voided']]),
        JET_API.'/jet/admin/rounds/812' => Http::sequence()
            ->push(jetRoundResponse(['status' => 'running', 'crash_multiplier' => null, 'server_seed' => null, 'proof' => null]))
            ->push(jetRoundResponse(['status' => 'voided', 'voided_at' => '2026-12-04T09:01:00+00:00', 'voided_by' => 'gms:Amina Admin', 'void_reason' => 'Stream froze'])),
    ]);

    Livewire::test(JetRoundDetailPage::class, ['round' => 812])
        ->assertSee('Hidden until settled')
        ->callAction('voidRound', data: ['reason' => 'Stream froze'])
        ->assertNotified('Round voided')
        ->assertActionHidden('voidRound');

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/jet/admin/rounds/812/void')
        && $request->data() === ['reason' => 'Stream froze', 'admin_user' => "Amina Admin (GMS #{$admin->id})"]);
});

it('requires a reason to void a round', function (): void {
    signInWithRole('admin');
    Http::fake([JET_API.'/jet/admin/rounds/812' => Http::response(jetRoundResponse(['status' => 'betting']))]);

    Livewire::test(JetRoundDetailPage::class, ['round' => 812])
        ->callAction('voidRound', data: ['reason' => ''])
        ->assertHasActionErrors(['reason' => 'required']);

    Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/void'));
});

it('offers no void for a crashed, settled or voided round and shows the proof once settled', function (string $status): void {
    signInWithRole('admin');
    Http::fake([JET_API.'/jet/admin/rounds/812' => Http::response(jetRoundResponse(['status' => $status]))]);

    Livewire::test(JetRoundDetailPage::class, ['round' => 812])
        ->assertActionHidden('voidRound')
        ->assertSee('seed812');
})->with(['crashed', 'settled', 'voided']);

it('shows the Kadi API\'s refusal when the round crashed meanwhile and changes nothing', function (): void {
    signInWithRole('admin');
    Http::fake([
        JET_API.'/jet/admin/rounds/812/void' => Http::response(['success' => false, 'message' => 'This round has crashed and is being settled', 'code' => 'round_settling'], 409),
        JET_API.'/jet/admin/rounds/812' => Http::response(jetRoundResponse(['status' => 'running'])),
    ]);

    Livewire::test(JetRoundDetailPage::class, ['round' => 812])
        ->callAction('voidRound', data: ['reason' => 'Stream froze'])
        ->assertNotified(Notification::make()->title('Could not void the round')->body('This round has crashed and is being settled')->warning());
});

it('keeps voiding to admins', function (string $role): void {
    signInWithRole($role);
    Http::fake([JET_API.'/jet/admin/rounds/812' => Http::response(jetRoundResponse(['status' => 'running']))]);

    Livewire::test(JetRoundDetailPage::class, ['round' => 812])->assertActionHidden('voidRound');
})->with(['manager', 'finance']);
