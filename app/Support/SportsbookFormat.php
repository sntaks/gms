<?php

namespace App\Support;

use App\Models\Site\SbFixture;
use App\Models\Site\SbMarket;

/**
 * Labels and colours for the Kadi site's sportsbook, as staff should read them
 * (kadi docs/backoffice-api.md, sportsbook-sports.md, sportsbook-in-play.md).
 */
final class SportsbookFormat
{
    /**
     * `sb_markets.suspension_reason` values.
     *
     * @var array<string, string>
     */
    public const SUSPENSION_REASONS = [
        'manual' => 'Suspended by staff',
        'insufficient-bookmakers' => 'Too few bookmakers',
        'kicked-off' => 'Kicked off',
        'stale-odds' => 'Stale odds',
        'score-changed' => 'Score just changed',
        'live-feed-stale' => 'Live feed stale',
        'late-phase' => 'Late in the match',
        'line-decided' => 'Line decided by the score',
        'in-play-off' => 'In-play is off',
    ];

    /**
     * How staff record a result, per `sb_sports.slug`: the highest score the site accepts
     * (kadi config sportsbook.sports.*.max_score) and what the score means (docs/sportsbook-sports.md).
     * Only football has half-time markets.
     *
     * @var array<string, array{max: int, hint: string, half_time: bool}>
     */
    public const RESULT_RULES = [
        'football' => ['max' => 99, 'half_time' => true, 'hint' => 'Full-time score after 90 minutes. Add the half-time score to settle half-time/full-time bets.'],
        'basketball' => ['max' => 300, 'half_time' => false, 'hint' => 'Final score including overtime.'],
        'ice-hockey' => ['max' => 30, 'half_time' => false, 'hint' => 'Final score including overtime. A level score voids the Winner.'],
        'tennis' => ['max' => 3, 'half_time' => false, 'hint' => 'Sets won by each player, e.g. 2-1.'],
        'cricket' => ['max' => 1, 'half_time' => false, 'hint' => 'Winner 1-0 or 0-1. A Test draw or a tie 0-0. No result or abandoned: void the match.'],
        'rugby' => ['max' => 150, 'half_time' => false, 'hint' => 'Real points. A level rugby league score voids the Winner.'],
        'boxing' => ['max' => 1, 'half_time' => false, 'hint' => 'Winner 1-0 or 0-1, a draw 0-0. No contest: void the match.'],
        'mma' => ['max' => 1, 'half_time' => false, 'hint' => 'Winner 1-0 or 0-1, a draw 0-0 (it voids both fighters). No contest: void the match.'],
    ];

    /**
     * `sb_bets.reject_reason` values from the site's in-play re-check (AcceptInPlayBet).
     * Anything else is the Kadi API's refusal code (e.g. `insufficient_funds`), shown humanised.
     *
     * @var array<string, string>
     */
    public const REJECT_REASONS = [
        'live_market_closed' => 'Live market closed during the delay',
        'selection_closed' => 'Selection closed during the delay',
        'live_price_stale' => 'Live price went stale during the delay',
        'live_score_changed' => 'Score changed during the delay',
        'live_price_changed' => 'Live price moved against the player',
        'player_token_invalid' => 'Player signed out before it was sent',
    ];

    /**
     * Live feed health of a match from the age of its newest live price.
     *
     * @var array<string, string>
     */
    public const FEED_HEALTH = [
        'fresh' => 'Fresh',
        'ageing' => 'Ageing',
        'stale' => 'Stale',
        'none' => 'No live price',
    ];

    /**
     * Fixture states shown to staff, derived from the site's columns.
     *
     * @var array<string, string>
     */
    public const FIXTURE_STATES = [
        'upcoming' => 'Upcoming',
        'live' => 'Live',
        'awaiting_result' => 'Awaiting result',
        'resulted' => 'Resulted',
        'cancelled' => 'Cancelled',
    ];

    /**
     * Hours after kick-off by which a match without a feed result is treated as over and needing a result.
     */
    public const MATCH_HOURS = 4;

    public static function fixtureState(SbFixture $fixture): string
    {
        return match (true) {
            $fixture->status === 'cancelled' => 'cancelled',
            $fixture->result !== null => 'resulted',
            $fixture->kicks_off_at->isFuture() => 'upcoming',
            $fixture->feed_completed_at === null && $fixture->kicks_off_at->gt(now()->subHours(self::MATCH_HOURS)) => 'live',
            default => 'awaiting_result',
        };
    }

    public static function fixtureStateColor(string $state): string
    {
        return match ($state) {
            'live' => 'danger',
            'awaiting_result' => 'warning',
            'resulted' => 'success',
            'upcoming' => 'info',
            default => 'gray',
        };
    }

    /**
     * e.g. "1X2", "Winner", "Total 2.5", "Handicap -1.5", "Arsenal goals 1.5".
     */
    public static function marketLabel(SbMarket $market): string
    {
        $line = $market->line === null ? '' : ' '.self::line((string) $market->line);
        $fixture = $market->fixture;

        return match ($market->type) {
            // A two-way h2h (basketball, ice hockey…) has no draw and settles including overtime.
            'h2h' => $market->selections->contains('outcome', 'draw') ? '1X2' : 'Winner',
            'totals' => 'Total'.$line,
            'spreads' => 'Handicap'.($market->line === null ? '' : ' '.self::signedLine((string) $market->line)),
            'home_team_totals' => ($fixture?->home_team ?? 'Home').' total'.$line,
            'away_team_totals' => ($fixture?->away_team ?? 'Away').' total'.$line,
            'double_chance' => 'Double chance',
            'draw_no_bet' => 'Draw no bet',
            'btts' => 'Both teams to score',
            'correct_score' => 'Correct score',
            'ht_ft' => 'Half time / full time',
            default => ucfirst(str_replace('_', ' ', (string) $market->type)).$line,
        };
    }

    public static function rejectReason(?string $reason): ?string
    {
        if ($reason === null || $reason === '') {
            return null;
        }

        return self::REJECT_REASONS[$reason] ?? ucfirst(str_replace(['_', '-'], ' ', $reason));
    }

    /**
     * `fresh` under the site's suspension age, `ageing` until its health alert, then `stale`.
     */
    public static function feedHealth(?int $priceAgeSeconds): string
    {
        return match (true) {
            $priceAgeSeconds === null => 'none',
            $priceAgeSeconds < (int) config('sportsbook.in_play.live_stale_seconds') => 'fresh',
            $priceAgeSeconds < (int) config('sportsbook.in_play.feed_alert_seconds') => 'ageing',
            default => 'stale',
        };
    }

    public static function feedHealthColor(string $health): string
    {
        return match ($health) {
            'fresh' => 'success',
            'ageing' => 'warning',
            default => 'danger',
        };
    }

    public static function suspensionReason(?string $reason): ?string
    {
        if ($reason === null) {
            return null;
        }

        return self::SUSPENSION_REASONS[$reason] ?? ucfirst(str_replace('-', ' ', $reason));
    }

    /**
     * A handicap line as the home side's: "-1.5", "+0.5", "0".
     */
    public static function signedLine(string $line): string
    {
        $value = (float) $line;

        return ($value > 0 ? '+' : '').self::line($line);
    }

    public static function line(string $line): string
    {
        return rtrim(rtrim(number_format((float) $line, 2, '.', ''), '0'), '.');
    }

    /**
     * Site amounts are integer cents.
     */
    public static function cents(int|string|null $cents): string
    {
        return Format::money(((int) ($cents ?? 0)) / 100);
    }
}
