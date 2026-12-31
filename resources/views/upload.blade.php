{{--
    The page behind an upload link. Publish it to change it:
    php artisan vendor:publish --tag=mcp-bridge-upload-page

    $state    open, invalid, received, used, ended or refused
    $message  what the state says, or what is wrong with the file that was sent
    Only while the link takes a file:
    $person   who the assistant is connected as, or null
    $tool     the title of the tool the file is for
    $field    the name of its input
    $types    the types it takes, such as .pdf or image/*; none for any
    $accept   the same for the browser's file picker
    $size     the largest file, such as 10 MB

    The form posts `file` back to the address it was opened at.
--}}
@php($takes = in_array($state, ['open', 'invalid'], true))
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ __('mcp-bridge::upload.direction') }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ __("mcp-bridge::upload.{$state}.title") }} · {{ config('app.name') }}</title>
    <style>
        :root {
            --paper: #f6f6f4; --card: #ffffff; --ink: #161615; --muted: #6b6a65; --line: #e4e3df; --soft: #f7f7f5;
            --brand: #161615; --brand-ink: #ffffff; --ok: #166534; --ok-bg: #ecf6ef; --bad: #991b1b; --bad-bg: #fbf0f0;
            --shadow: 0 1px 2px rgba(22, 22, 21, .05), 0 16px 40px -16px rgba(22, 22, 21, .18), 0 0 0 1px rgba(22, 22, 21, .06);
        }
        @media (prefers-color-scheme: dark) {
            :root {
                --paper: #0b0b0b; --card: #161615; --ink: #ededec; --muted: #a1a09a; --line: #333331; --soft: #1c1c1b;
                --brand: #ededec; --brand-ink: #0b0b0b; --ok: #86efac; --ok-bg: #0f1f15; --bad: #fca5a5; --bad-bg: #2a1212;
                --shadow: 0 1px 2px rgba(0, 0, 0, .5), 0 0 0 1px #262625;
            }
        }
        * { box-sizing: border-box; }
        html { color-scheme: light dark; }
        body { min-height: 100dvh; margin: 0; padding: 1.25rem; display: grid; place-content: center; justify-items: center; gap: 1.25rem; background: var(--paper); color: var(--ink); font: 15px/1.55 system-ui, -apple-system, "Segoe UI", sans-serif; }
        .app { font-weight: 600; }
        main { width: min(27rem, calc(100vw - 2.5rem)); padding: 1.75rem; border-radius: 16px; background: var(--card); box-shadow: var(--shadow); }
        h1 { margin: 0 0 .35rem; font-size: 1.3rem; line-height: 1.3; letter-spacing: -.01em; text-wrap: balance; }
        p { margin: 0; color: var(--muted); overflow-wrap: anywhere; }
        .mark { display: grid; place-items: center; width: 2.75rem; height: 2.75rem; margin-bottom: 1rem; border-radius: 50%; background: var(--soft); color: var(--muted); }
        .mark.received { background: var(--ok-bg); color: var(--ok); }
        .for { margin-top: 1.25rem; }
        .for b { display: block; font-weight: 600; color: var(--ink); }
        .drop { position: relative; display: grid; justify-items: center; gap: .15rem; margin-top: .6rem; padding: 1.75rem 1rem; border: 1.5px dashed var(--line); border-radius: 12px; background: var(--soft); text-align: center; cursor: pointer; transition: border-color .15s; }
        .drop:hover, .drop.over { border-color: var(--ink); }
        .drop:focus-within { outline: 2px solid var(--ink); outline-offset: 2px; }
        .drop svg { margin-bottom: .35rem; color: var(--muted); }
        .drop input { position: absolute; inset: 0; width: 100%; opacity: 0; cursor: pointer; }
        .drop strong { max-width: 100%; font-weight: 600; overflow-wrap: anywhere; }
        .drop small, .warning { color: var(--muted); font-size: .85rem; }
        .limits { margin-top: .5rem; font-size: .85rem; }
        .error { margin-top: .75rem; padding: .6rem .8rem; border-radius: 10px; background: var(--bad-bg); color: var(--bad); font-size: .9rem; }
        button { width: 100%; min-height: 2.75rem; margin-top: 1.25rem; border: 0; border-radius: 10px; background: var(--brand); color: var(--brand-ink); font: inherit; font-weight: 600; cursor: pointer; }
        button:disabled { opacity: .6; cursor: default; }
        button:focus-visible { outline: 2px solid var(--ink); outline-offset: 2px; }
        progress { display: block; width: 100%; height: 6px; margin-top: .75rem; accent-color: var(--brand); }
        .warning { margin-top: 1rem; }
        [hidden] { display: none; }
        @media (prefers-reduced-motion: reduce) { * { transition: none; } }
    </style>
</head>
<body>
<div class="app">{{ config('app.name') }}</div>
<main data-upload data-failed="{{ __('mcp-bridge::upload.open.failed') }}" data-sending="{{ __('mcp-bridge::upload.open.sending') }}">
    @unless ($takes)
        <div class="mark {{ $state }}" aria-hidden="true">
            <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                @if ($state === 'received')
                    <path d="M5 12.5l4.5 4.5L19 7.5"/>
                @else
                    <circle cx="12" cy="12" r="9"/><path d="M12 7.5v5M12 16h.01"/>
                @endif
            </svg>
        </div>
    @endunless

    <h1>{{ __("mcp-bridge::upload.{$state}.title") }}</h1>

    @if ($takes)
        <p>{{ $person === null ? __('mcp-bridge::upload.open.text', ['app' => config('app.name')]) : __('mcp-bridge::upload.open.person', ['app' => config('app.name'), 'person' => $person]) }}</p>

        <form method="post" action="{{ request()->getRequestUri() }}" enctype="multipart/form-data">
            <p class="for"><b>{{ $field }}</b>{{ $tool }}</p>
            <label class="drop">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 16V5M7.5 9.5L12 5l4.5 4.5M5 19h14"/></svg>
                <strong data-name>{{ __('mcp-bridge::upload.open.choose') }}</strong>
                <small>{{ __('mcp-bridge::upload.open.drop') }}</small>
                <input type="file" name="file" required @if ($accept !== []) accept="{{ implode(',', $accept) }}" @endif aria-describedby="limits @if ($state === 'invalid') error @endif">
            </label>
            <p class="limits" id="limits">{{ __('mcp-bridge::upload.open.size', ['size' => $size]) }}@if ($types !== []) · <bdi>{{ implode(', ', $types) }}</bdi>@endif</p>
            <p class="error" id="error" role="alert" @if ($state !== 'invalid') hidden @endif>{{ $state === 'invalid' ? $message : '' }}</p>
            <progress max="1" value="0" aria-label="{{ __('mcp-bridge::upload.open.sending') }}" hidden></progress>
            <button type="submit">{{ __('mcp-bridge::upload.open.send') }}</button>
        </form>

        <p class="warning">{{ __('mcp-bridge::upload.open.warning') }}</p>
    @else
        <p role="status">{{ $message }}</p>
    @endif
</main>
<script>
    // The form works without this. With it, the page says which file was
    // chosen and how much of it is sent. Listened for on the document, since
    // the answer's page takes the place of this one.
    const find = (selector) => document.querySelector(selector);

    document.addEventListener('change', (event) => {
        if (event.target.files?.length) find('[data-name]').textContent = event.target.files[0].name;
    });

    ['dragover', 'dragleave', 'drop'].forEach((name) => document.addEventListener(name, (event) => {
        event.target.closest?.('.drop')?.classList.toggle('over', name === 'dragover');
    }));

    document.addEventListener('submit', (event) => {
        const [main, button, progress, error] = ['main', 'button', 'progress', '.error'].map(find);
        const label = button.textContent;
        const request = new XMLHttpRequest();
        const failed = () => {
            button.disabled = false;
            button.textContent = label;
            progress.hidden = true;
            error.textContent = main.dataset.failed;
            error.hidden = false;
        };

        event.preventDefault();
        button.disabled = true;
        button.textContent = main.dataset.sending;
        progress.hidden = false;
        error.hidden = true;

        request.open('POST', event.target.action);
        request.setRequestHeader('Accept', 'text/html');
        request.upload.onprogress = ({ loaded, total }) => { progress.value = loaded / total; };
        request.onerror = failed;
        request.onload = () => {
            const page = new DOMParser().parseFromString(request.responseText, 'text/html').querySelector('main[data-upload]');

            page === null ? failed() : main.replaceWith(page);
        };
        request.send(new FormData(event.target));
    });
</script>
</body>
</html>
