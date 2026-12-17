@extends('layouts.app')

@php
    $seo = [
        'title' => __('chess.ratings.title').' - EduGames.uz',
        'description' => __('chess.ratings.description'),
        'canonical' => url()->current(),
        'robots' => 'index, follow, max-snippet:-1, max-image-preview:large, max-video-preview:-1',
    ];
    $classes = ['blitz', 'rapid'];
@endphp

@push('head')
    @vite('resources/chess/ratings.js')
@endpush

@section('content')
    @include('pages.games.chess.partials.boot')
    @include('pages.games.chess.partials.icons')
    @include('pages.games.chess.partials.online-icons')

    <section class="dashboard-surface">
        @include('pages.games.chess.partials.header', ['active' => 'ratings'])
        <div class="dashboard-surface-body">
            <div data-chess-page="ratings" class="chess-ratings">
                <div class="chess-ratings__head">
                    <h2 class="chess-section-title">{{ __('chess.ratings.heading') }}</h2>
                    <div class="chess-seg chess-seg--two" role="tablist" aria-label="{{ __('chess.ratings.classes') }}">
                        @foreach ($classes as $class)
                            <button type="button" role="tab" id="chess-tab-{{ $class }}" data-class-tab="{{ $class }}" aria-controls="chess-panel-{{ $class }}" aria-selected="{{ $loop->first ? 'true' : 'false' }}" class="chess-seg__item chess-seg__button">
                                <span class="chess-seg__face"><span class="chess-seg__name">{{ __('chess.ratings.class_'.$class) }}</span></span>
                            </button>
                        @endforeach
                    </div>
                </div>

                @foreach ($classes as $class)
                    @php
                        $board = $boards[$class];
                        $mine = $board['you'] ?? null;
                    @endphp
                    <div class="chess-ratings__panel" role="tabpanel" id="chess-panel-{{ $class }}" aria-labelledby="chess-tab-{{ $class }}" data-class-panel="{{ $class }}">
                        <p class="chess-lobby__note">{{ __('chess.ratings.class_'.$class.'_note') }}</p>
                        @auth
                            @if ($mine)
                                <p class="chess-notice chess-notice--info">
                                    <x-menu.icon name="ranking-star" class="h-4 w-4 shrink-0" aria-hidden="true" />
                                    {{ __('chess.ratings.your_place', ['rank' => $mine['rank'], 'rating' => $mine['rating'], 'league' => __('chess.leagues.'.$mine['league'])]) }}
                                </p>
                            @else
                                <p class="chess-notice chess-notice--info">
                                    <x-menu.icon name="info" class="h-4 w-4 shrink-0" aria-hidden="true" />
                                    {{ __('chess.ratings.not_listed') }}
                                </p>
                            @endif
                        @endauth

                        @if (count($board['rows']) === 0)
                            <div class="chess-empty">
                                <span class="chess-empty__tile"><x-menu.icon name="ranking-star" class="h-5 w-5" aria-hidden="true" /></span>
                                <div class="chess-empty__body"><p>{{ __('chess.ratings.empty') }}</p></div>
                            </div>
                        @else
                            <div class="chess-table-wrap">
                                <table class="chess-table">
                                    <caption class="chess-sr">{{ __('chess.ratings.class_'.$class) }}</caption>
                                    <thead>
                                        <tr>
                                            <th scope="col">{{ __('chess.ratings.col_rank') }}</th>
                                            <th scope="col">{{ __('chess.ratings.col_player') }}</th>
                                            <th scope="col" class="chess-ratings__league">{{ __('chess.ratings.col_league') }}</th>
                                            <th scope="col" class="chess-ratings__games">{{ __('chess.ratings.col_games') }}</th>
                                            <th scope="col">{{ __('chess.ratings.col_rating') }}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($board['rows'] as $row)
                                            @php $isMe = auth()->check() && ($boot['user']['pid'] ?? null) === $row['pid']; @endphp
                                            <tr class="{{ $isMe ? 'chess-arena__row--me' : '' }}">
                                                <td class="chess-arena__rank">{{ $row['rank'] }}</td>
                                                <td>
                                                    <span class="chess-arena__player">
                                                        <span class="chess-avatar {{ $isMe ? 'chess-avatar--you' : '' }}" aria-hidden="true">{{ mb_strtoupper(mb_substr($row['handle'], 0, 1)) }}</span>
                                                        <span class="chess-arena__name">{{ $row['handle'] }}@if ($isMe) ({{ __('chess.ratings.you') }})@endif</span>
                                                    </span>
                                                </td>
                                                <td class="chess-ratings__league">{{ __('chess.leagues.'.$row['league']) }}</td>
                                                <td class="chess-ratings__games">{{ $row['games'] }}</td>
                                                <td><strong>{{ $row['rating'] }}</strong></td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @endif
                    </div>
                @endforeach

                <p class="chess-arenas__note">{{ __('chess.ratings.note') }}</p>
            </div>
        </div>
    </section>
@endsection
