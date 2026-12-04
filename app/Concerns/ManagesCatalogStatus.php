<?php

namespace App\Concerns;

use App\Exceptions\GameApiException;
use App\Services\GameApiService;
use App\Support\Format;
use App\Support\StaffIdentity;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Log;

/**
 * A game's or product's status on the Kadi API changes only with a reason and the
 * staff member (`reason`, `admin_user`), kept in the API's catalog_status_changes.
 * Status is sent only when it changed, so editing other fields needs no reason.
 */
trait ManagesCatalogStatus
{
    /**
     * The status select, the record's current status, and a reason asked only when the status changes.
     *
     * @param  array<string, string>  $statuses
     * @return list<Component>
     */
    protected static function statusFields(array $statuses): array
    {
        $changed = fn (Get $get): bool => filled($get('status')) && $get('status') !== $get('current_status');

        return [
            Hidden::make('current_status'),
            Select::make('status')->options($statuses)->required()->live(),
            Textarea::make('status_reason')
                ->label('Reason for the status change')
                ->helperText('Kept on the Kadi API with your name.')
                ->minLength(3)
                ->maxLength(500)
                ->required($changed)
                ->visible($changed),
        ];
    }

    /**
     * The payload with the status and its reason when the status changed, without the status when it did not.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $record
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected static function withStatusChange(array $payload, array $record, array $data): array
    {
        unset($payload['status']);

        if (($data['status'] ?? null) === null || $data['status'] === ($record['status'] ?? null)) {
            return $payload;
        }

        return [
            ...$payload,
            'status' => $data['status'],
            'reason' => trim((string) ($data['status_reason'] ?? '')),
            'admin_user' => StaffIdentity::adminUser(auth()->user()),
        ];
    }

    /**
     * @param  'game'|'product'  $kind
     */
    protected function statusHistoryAction(string $kind): Action
    {
        return Action::make('statusHistory')
            ->label('Status history')
            ->icon('heroicon-o-clock')
            ->color('gray')
            ->modalHeading(fn (array $record): string => 'Status history: '.$record['name'])
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Close')
            ->modalContent(function (array $record) use ($kind): View {
                $changes = $this->fetchStatusChanges($kind, $record['code']);

                return view('filament.pages.partials.catalog-status-history', [
                    'lines' => $changes === null ? null : array_map(static::statusChangeLine(...), $changes),
                ]);
            });
    }

    /**
     * Newest first, or null when the Kadi API could not be reached.
     *
     * @param  'game'|'product'  $kind
     * @return list<array<string, mixed>>|null
     */
    protected function fetchStatusChanges(string $kind, string $code): ?array
    {
        try {
            $api = app(GameApiService::class);
            $page = $kind === 'game' ? $api->listGameStatusChanges($code) : $api->listProductStatusChanges($code);
        } catch (GameApiException $e) {
            Log::warning('Catalogue status history failed', ['kind' => $kind, 'code' => $code, 'error' => $e->getMessage()]);

            return null;
        }

        return array_values(array_filter($page['items'] ?? [], 'is_array'));
    }

    /**
     * @param  array<string, mixed>  $change
     */
    public static function statusChangeLine(array $change): string
    {
        $label = fn (?string $status): string => self::STATUSES[$status] ?? ucfirst((string) ($status ?? '—'));

        return Format::dateTime($change['created_at'] ?? null).': '.$label($change['from_status'] ?? null).' → '.$label($change['to_status'] ?? null)
            .' · '.($change['admin_user'] ?? $change['actor'] ?? 'System').(filled($change['reason'] ?? null) ? ': '.$change['reason'] : '');
    }
}
