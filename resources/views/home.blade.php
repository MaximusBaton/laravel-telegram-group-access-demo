@extends('layouts.page')

@section('title', 'Home')

@section('style')
    .home { max-width: 680px; margin: 8vh auto 0; padding: 32px; }
    .home h1 { margin-top: 0; font-size: 26px; line-height: 1.3; }
    .home .links { display: flex; gap: 12px; flex-wrap: wrap; margin: 24px 0; }
    .home ul { padding-left: 20px; }
@endsection

@section('body')
    <div class="wrap">
        <div class="panel home">
            <h1>Telegram bot for a private group: who gets in, for how long, and what happens when access ends</h1>
            <p class="muted">
                A demo with a Laravel admin panel. The group and the people in it are fictional.
            </p>
            <ul>
                <li>The admin hands out access codes, or another system grants access through the API.</li>
                <li>The bot lets in only people with valid access, reminds them before it ends and removes them when it does.</li>
            </ul>
            <div class="links">
                @if (Route::has('simulator.show'))
                    <a class="button" href="{{ route('simulator.show') }}">Simulator</a>
                @endif
                <a class="button secondary" href="{{ url('/admin') }}">Admin panel</a>
            </div>
            @if (Route::has('simulator.show'))
                <p class="muted">
                    The simulator plays Telegram inside this app, so you can try the whole flow without a Telegram account.
                </p>
            @endif
        </div>
    </div>
@endsection
