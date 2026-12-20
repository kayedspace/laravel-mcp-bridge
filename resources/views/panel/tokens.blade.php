@extends('mcp-bridge::panel.layout')

@section('title', __('mcp-bridge::panel.tokens.title'))

@section('content')
    <h1>{{ __('mcp-bridge::panel.tokens.heading') }}</h1>
    <p>{{ __('mcp-bridge::panel.tokens.intro') }}</p>

    <div class="tiles">
        <div class="tile"><strong>{{ $summary['active'] }}</strong><span>{{ __('mcp-bridge::panel.tokens.active') }}</span></div>
        <div class="tile"><strong>{{ $summary['calls'] }}</strong><span>{{ __('mcp-bridge::panel.tokens.calls') }}</span></div>
        <div class="tile"><strong>{{ $summary['refused'] }}</strong><span>{{ __('mcp-bridge::panel.tokens.refused') }}</span></div>
        <div class="tile"><strong>{{ $summary['lastUsed']?->diffForHumans() ?? __('mcp-bridge::panel.common.never') }}</strong><span>{{ __('mcp-bridge::panel.tokens.last_call') }}</span></div>
    </div>

    @if (session('mcp-bridge.plain'))
        <section class="card plain">
            <h2>{{ __('mcp-bridge::panel.tokens.issued_heading') }}</h2>
            <p>{{ __('mcp-bridge::panel.tokens.issued_body') }}</p>
            <code>{{ session('mcp-bridge.plain') }}</code>
            @if ($servers !== [])
                <p>{{ __('mcp-bridge::panel.tokens.issued_servers') }}</p>
                <ul>
                    @foreach ($servers as $server)
                        <li>{{ $server['name'] }}: <code>{{ $server['url'] }}</code></li>
                    @endforeach
                </ul>
            @endif
        </section>
    @endif

    @if (session('mcp-bridge.status'))
        <section class="card notice"><p>{{ session('mcp-bridge.status') }}</p></section>
    @endif

    <div class="toolbar">
        <h2 style="margin:0">{{ __('mcp-bridge::panel.tokens.list_heading') }}</h2>
        @if ($holdsTokens)
            <button class="button" type="button" data-open="issue-token">{{ __('mcp-bridge::panel.tokens.issue') }}</button>
        @endif
    </div>

    @unless ($holdsTokens)
        <section class="card notice">
            <h2>{{ __('mcp-bridge::panel.tokens.cannot_hold_heading') }}</h2>
            <p>{{ __('mcp-bridge::panel.tokens.cannot_hold_body', ['trait' => 'HasMcpTokens']) }}</p>
        </section>
    @endunless

    <section class="card">
        @forelse ($tokens as $token)
            <div class="token {{ $token->isUsable() ? '' : 'revoked' }}">
                <div>
                    <strong>{{ $token->name }}</strong>
                    <div class="meta">
                        {{ __('mcp-bridge::panel.tokens.scopes') }} <b>{{ $token->scopes === [] ? __('mcp-bridge::panel.tokens.no_scopes') : implode(', ', $token->scopes) }}</b>
                        @if ($token->client) {{ __('mcp-bridge::panel.tokens.for') }} <b>{{ $token->client }}</b> @endif
                        @if ($token->revoked_at)
                            {{ __('mcp-bridge::panel.tokens.revoked', ['when' => $token->revoked_at->diffForHumans()]) }}
                        @elseif ($token->expires_at)
                            {{ __('mcp-bridge::panel.tokens.expires', ['when' => $token->expires_at->toDayDateTimeString()]) }}
                        @else
                            {{ __('mcp-bridge::panel.tokens.never_expires') }}
                        @endif
                    </div>
                    <div class="usage">
                        <span><b>{{ $usage[$token->getKey()]['calls'] ?? 0 }}</b> {{ __('mcp-bridge::panel.tokens.calls_in_days') }}</span>
                        <span><b>{{ $usage[$token->getKey()]['refused'] ?? 0 }}</b> {{ __('mcp-bridge::panel.tokens.refused_count') }}</span>
                        <span>{{ __('mcp-bridge::panel.tokens.last_used') }} <b>{{ $token->last_used_at?->diffForHumans() ?? __('mcp-bridge::panel.common.never') }}</b></span>
                        <a class="meta" href="{{ route('mcp-bridge.panel.activity', ['token' => $token->getKey()]) }}">{{ __('mcp-bridge::panel.tokens.activity') }}</a>
                    </div>
                </div>
                @if ($token->isUsable())
                    <form method="post" action="{{ route('mcp-bridge.panel.tokens.destroy', $token) }}">
                        @csrf
                        @method('DELETE')
                        <button class="button danger" type="submit">{{ __('mcp-bridge::panel.tokens.revoke') }}</button>
                    </form>
                @endif
            </div>
        @empty
            <p class="empty">{{ __('mcp-bridge::panel.tokens.empty') }}</p>
        @endforelse
        @if ($tokens->hasPages())
            <div class="pager">
                <span>@if ($tokens->previousPageUrl()) <a href="{{ $tokens->previousPageUrl() }}">{{ __('mcp-bridge::panel.common.newer') }}</a> @endif</span>
                <span>{{ __('mcp-bridge::panel.common.page', ['current' => $tokens->currentPage(), 'last' => $tokens->lastPage(), 'total' => $tokens->total()]) }}</span>
                <span>@if ($tokens->nextPageUrl()) <a href="{{ $tokens->nextPageUrl() }}">{{ __('mcp-bridge::panel.common.older') }}</a> @endif</span>
            </div>
        @endif
    </section>

    @if ($holdsTokens)
        <dialog id="issue-token" @if ($errors->any() || request()->boolean('issue')) data-reopen @endif>
            <form method="post" action="{{ route('mcp-bridge.panel.tokens.store') }}">
                @csrf
                <h2>{{ __('mcp-bridge::panel.tokens.form.title') }}</h2>
                <p>{{ __('mcp-bridge::panel.tokens.form.intro') }}</p>

                <label for="name">{{ __('mcp-bridge::panel.tokens.form.name') }} <small>{{ __('mcp-bridge::panel.tokens.form.name_help') }}</small></label>
                <input type="text" id="name" name="name" value="{{ old('name') }}" placeholder="{{ __('mcp-bridge::panel.tokens.form.name_placeholder') }}" required>
                @error('name') <div class="error">{{ $message }}</div> @enderror

                <label>{{ __('mcp-bridge::panel.tokens.form.scopes') }} <small>{{ __('mcp-bridge::panel.tokens.form.scopes_help') }}</small></label>
                <div class="scopes">
                    <label><input type="checkbox" name="scopes[]" value="*" @checked(in_array('*', old('scopes', []), true))> {{ __('mcp-bridge::panel.tokens.form.every_scope') }}</label>
                    @foreach ($known as $scope)
                        <label><input type="checkbox" name="scopes[]" value="{{ $scope }}" @checked(in_array($scope, old('scopes', []), true))> {{ $scope }}</label>
                    @endforeach
                </div>
                @error('scopes') <div class="error">{{ $message }}</div> @enderror

                <label for="other_scopes">{{ __('mcp-bridge::panel.tokens.form.other_scopes') }} <small>{{ __('mcp-bridge::panel.tokens.form.other_scopes_help') }}</small></label>
                <input type="text" id="other_scopes" name="other_scopes" value="{{ old('other_scopes') }}" placeholder="{{ __('mcp-bridge::panel.tokens.form.other_scopes_placeholder') }}">
                @error('other_scopes') <div class="error">{{ $message }}</div> @enderror

                <label for="client">{{ __('mcp-bridge::panel.tokens.form.client') }} <small>{{ __('mcp-bridge::panel.tokens.form.client_help') }}</small></label>
                <input type="text" id="client" name="client" value="{{ old('client') }}" placeholder="{{ __('mcp-bridge::panel.tokens.form.client_placeholder') }}">
                @error('client') <div class="error">{{ $message }}</div> @enderror

                @if ($maxDays === null)
                    <label for="expires_in_days">{{ __('mcp-bridge::panel.tokens.form.expires') }} <small>{{ __('mcp-bridge::panel.tokens.form.expires_open_help') }}</small></label>
                    <input type="number" id="expires_in_days" name="expires_in_days" value="{{ old('expires_in_days', $defaultDays) }}" min="1" max="3650">
                @else
                    <label for="expires_in_days">{{ __('mcp-bridge::panel.tokens.form.expires') }} <small>{{ __('mcp-bridge::panel.tokens.form.expires_capped_help', ['max' => $maxDays]) }}</small></label>
                    <input type="number" id="expires_in_days" name="expires_in_days" value="{{ old('expires_in_days', $defaultDays) }}" min="1" max="{{ $maxDays }}" required>
                @endif
                @error('expires_in_days') <div class="error">{{ $message }}</div> @enderror

                <div class="actions">
                    <button class="button quiet" type="button" data-close>{{ __('mcp-bridge::panel.tokens.form.cancel') }}</button>
                    <button class="button" type="submit">{{ __('mcp-bridge::panel.tokens.form.submit') }}</button>
                </div>
            </form>
        </dialog>
    @endif
@endsection
