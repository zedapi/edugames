<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DailyGuestExperimentStat extends Model
{
    protected $fillable = [
        'stat_date',
        'experiment',
        'variant',
        'guests_count',
        'exposed_count',
        'cumulative_guests_count',
        'cumulative_exposed_count',
        'play_page_views',
        'round_starts',
        'limit_reached',
        'refusals',
        'modal_marked',
        'modal_delivered',
        'gate_clicks_google',
        'gate_clicks_register',
        'gate_clicks_login',
        'registrations',
        'registrations_exposed',
        'unbound_starts',
        'exempt_starts',
        'returned_next_day',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'stat_date' => 'date',
            'guests_count' => 'integer',
            'exposed_count' => 'integer',
            'cumulative_guests_count' => 'integer',
            'cumulative_exposed_count' => 'integer',
            'play_page_views' => 'integer',
            'round_starts' => 'integer',
            'limit_reached' => 'integer',
            'refusals' => 'integer',
            'modal_marked' => 'integer',
            'modal_delivered' => 'integer',
            'gate_clicks_google' => 'integer',
            'gate_clicks_register' => 'integer',
            'gate_clicks_login' => 'integer',
            'registrations' => 'integer',
            'registrations_exposed' => 'integer',
            'unbound_starts' => 'integer',
            'exempt_starts' => 'integer',
            'returned_next_day' => 'integer',
            'completed_at' => 'datetime',
        ];
    }
}
