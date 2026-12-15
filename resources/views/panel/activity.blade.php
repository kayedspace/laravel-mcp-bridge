@extends('mcp-bridge::panel.layout')

@section('title', __('mcp-bridge::panel.activity.title'))

@section('content')
    <h1>{{ __('mcp-bridge::panel.activity.heading') }}</h1>
    <p>{{ __('mcp-bridge::panel.activity.intro') }}</p>

    <section class="card">
        <form method="get" class="filters">
            <div>
                <label for="token">{{ __('mcp-bridge::panel.activity.token') }}</label>
                <select id="token" name="token">
                    <option value="">{{ __('mcp-bridge::panel.activity.any_token') }}</option>
                    @foreach ($tokens as $token)
                        <option value="{{ $token->getKey() }}" @selected((string) $filters['token'] === (string) $token->getKey())>{{ $token->name }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="outcome">{{ __('mcp-bridge::panel.activity.outcome') }}</label>
                <select id="outcome" name="outcome">
                    <option value="">{{ __('mcp-bridge::panel.activity.any_outcome') }}</option>
                    @foreach (['allowed', 'refused', 'failed'] as $outcome)
                        <option value="{{ $outcome }}" @selected($filters['outcome'] === $outcome)>{{ __('mcp-bridge::panel.activity.outcomes.'.$outcome) }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="tool">{{ __('mcp-bridge::panel.activity.tool') }}</label>
                <input type="text" id="tool" name="tool" value="{{ $filters['tool'] }}" placeholder="{{ __('mcp-bridge::panel.activity.tool_placeholder') }}">
            </div>
            <button class="button quiet" type="submit">{{ __('mcp-bridge::panel.activity.filter') }}</button>
        </form>
    </section>

    <section class="card">
        @if ($calls->isEmpty())
            <p class="empty">{{ __('mcp-bridge::panel.activity.empty') }}</p>
        @else
            <ul class="calls">
                @foreach ($calls as $call)
                    <li class="call">
                        <div class="call-head">
                            <code class="call-tool">{{ $call->tool }}</code>
                            <span class="badge {{ $call->outcome }}">{{ __('mcp-bridge::panel.activity.badges.'.$call->outcome) }}</span>
                            <time class="call-when" datetime="{{ $call->created_at?->toIso8601String() }}" title="{{ $call->created_at?->toDateTimeString() }}">{{ $call->created_at?->diffForHumans() }}</time>
                        </div>
                        <div class="call-meta">
                            @if ($call->error_code) <span class="mono">{{ $call->error_code }}</span> @endif
                            <span>{{ $call->credential === 'package token' ? ($tokens->firstWhere('id', $call->token_id)?->name ?? __('mcp-bridge::panel.activity.package_token')) : $call->credential }}</span>
                            @if ($call->client) <span>{{ $call->client }}</span> @endif
                            <span>{{ $call->duration_ms }} ms</span>
                            @if ($call->arguments === [])
                                <span>{{ __('mcp-bridge::panel.activity.no_arguments') }}</span>
                            @endif
                        </div>
                        @if ($call->arguments !== [])
                            <details class="call-args">
                                <summary>{{ trans_choice('mcp-bridge::panel.activity.arguments', count($call->arguments)) }}</summary>
                                <pre>{{ json_encode($call->arguments, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}</pre>
                            </details>
                        @endif
                    </li>
                @endforeach
            </ul>
            <div class="pager">
                <span>@if ($calls->previousPageUrl()) <a href="{{ $calls->previousPageUrl() }}">{{ __('mcp-bridge::panel.common.newer') }}</a> @endif</span>
                <span>{{ __('mcp-bridge::panel.common.page', ['current' => $calls->currentPage(), 'last' => $calls->lastPage(), 'total' => $calls->total()]) }}</span>
                <span>@if ($calls->nextPageUrl()) <a href="{{ $calls->nextPageUrl() }}">{{ __('mcp-bridge::panel.common.older') }}</a> @endif</span>
            </div>
        @endif
    </section>
@endsection
