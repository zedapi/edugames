<span @class(['admin-live-person__link', 'admin-live-person__link--off' => ! $person['connected']])>{{ __('admin.live_broadcast.match.'.($person['connected'] ? 'online' : 'offline')) }}</span>
