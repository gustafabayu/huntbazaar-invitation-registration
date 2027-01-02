@php
    use App\Support\InvitationResolution;

    $isRegistered = $resolution->state === InvitationResolution::STATE_REGISTERED;
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ $eventName }} Invitation</title>
    <style>
        *, *::before, *::after { box-sizing: border-box; }
        :root {
            color-scheme: light;
            --paper: #f7f4ee;
            --surface: #fffdf9;
            --ink: #1f1c18;
            --muted: #514b42;
            --line: #d8d1c4;
            --accent: #8a1c2b;
            --accent-hover: #6f1522;
            --disabled-bg: #cfc7b8;
            --disabled-ink: #514b42;
            --error-bg: #fbeaea;
            --error-line: #a12b2b;
            --error-ink: #6e1414;
        }
        body {
            margin: 0;
            background: var(--paper);
            color: var(--ink);
            font-family: 'Instrument Sans', ui-sans-serif, system-ui, -apple-system, 'Segoe UI', sans-serif;
            line-height: 1.55;
        }
        .page {
            width: min(100% - 2rem, 40rem);
            margin: 0 auto;
            padding: 2.5rem 0 3rem;
        }
        header {
            padding-bottom: 1.25rem;
            margin-bottom: 1.75rem;
            border-bottom: 1px solid var(--line);
        }
        .brand {
            margin: 0;
            font-weight: 700;
            letter-spacing: 0.06em;
        }
        h1 {
            margin: 0.35rem 0 0.75rem;
            font-size: clamp(1.75rem, 6vw, 2.25rem);
            line-height: 1.15;
        }
        h2 {
            margin: 0;
            font-size: 1.35rem;
            line-height: 1.25;
        }
        .meta {
            margin: 0.25rem 0;
            color: var(--muted);
            font-size: 0.95rem;
        }
        .panel {
            padding: clamp(1.25rem, 5vw, 2rem);
            background: var(--surface);
            border: 1px solid var(--line);
            border-radius: 12px;
        }
        .lede {
            margin: 0.5rem 0 0;
            color: var(--muted);
        }
        .notice {
            margin-bottom: 1rem;
            padding: 0.75rem 1rem;
            border: 1px solid var(--error-line);
            border-radius: 6px;
            background: var(--error-bg);
            color: var(--error-ink);
        }
        .notice p {
            margin: 0;
        }
        .notice p + p {
            margin-top: 0.25rem;
        }
        .field {
            margin-top: 1.15rem;
        }
        label {
            display: block;
            margin-bottom: 0.35rem;
            font-weight: 600;
        }
        input {
            width: 100%;
            min-height: 44px;
            padding: 0.7rem 0.75rem;
            border: 1px solid #8f8779;
            border-radius: 6px;
            background: #ffffff;
            color: inherit;
            font: inherit;
        }
        input[readonly] {
            background: #eee9df;
            color: #3c3832;
        }
        input:focus-visible,
        button:focus-visible {
            outline: 3px solid var(--accent);
            outline-offset: 2px;
        }
        fieldset {
            margin: 1.15rem 0 0;
            padding: 0;
            border: 0;
        }
        legend {
            margin-bottom: 0.35rem;
            padding: 0;
            font-weight: 600;
        }
        .options {
            display: grid;
            gap: 0.6rem;
        }
        .option {
            display: flex;
            align-items: center;
            gap: 0.7rem;
            min-height: 44px;
            margin: 0;
            padding: 0.55rem 0.8rem;
            border: 1px solid #8f8779;
            border-radius: 6px;
            background: #ffffff;
            font-weight: 400;
            cursor: pointer;
        }
        .option input[type="radio"] {
            width: 1.15rem;
            height: 1.15rem;
            min-height: 0;
            margin: 0;
            padding: 0;
            accent-color: var(--accent);
            cursor: pointer;
        }
        .option input[type="radio"]:focus-visible {
            outline: 3px solid var(--accent);
            outline-offset: 2px;
        }
        .designer-list {
            display: grid;
            gap: 0.6rem;
            max-height: 24rem;
            overflow-y: auto;
            border: 1px solid var(--line);
            border-radius: 6px;
            padding: 0.55rem 0.8rem;
            background: #ffffff;
        }
        .designer-option {
            display: flex;
            align-items: center;
            gap: 0.7rem;
            min-height: 44px;
            margin: 0;
            padding: 0.55rem 0.8rem;
            border: 1px solid #8f8779;
            border-radius: 6px;
            background: #ffffff;
            font-weight: 400;
            cursor: pointer;
        }
        .designer-option input[type="checkbox"] {
            width: 1.15rem;
            height: 1.15rem;
            min-height: 0;
            margin: 0;
            padding: 0;
            accent-color: var(--accent);
            cursor: pointer;
            flex-shrink: 0;
        }
        .designer-option input[type="checkbox"]:focus-visible {
            outline: 3px solid var(--accent);
            outline-offset: 2px;
        }
        .designer-option input[type="checkbox"]:checked + span {
            font-weight: 600;
        }
        .designer-option input[type="checkbox"]:checked {
            background-color: var(--accent);
            border-color: var(--accent);
        }
        #designer-search {
            width: 100%;
            min-height: 44px;
            padding: 0.7rem 0.75rem;
            border: 1px solid #8f8779;
            border-radius: 6px;
            background: #ffffff;
            color: inherit;
            font: inherit;
            margin-bottom: 0.5rem;
        }
        #designer-search:focus-visible {
            outline: 3px solid var(--accent);
            outline-offset: 2px;
        }
        .hint {
            margin: 0.35rem 0 0;
            color: var(--muted);
            font-size: 0.875rem;
        }
        button {
            width: 100%;
            min-height: 44px;
            margin-top: 1.35rem;
            padding: 0.75rem 1.25rem;
            border: 0;
            border-radius: 6px;
            background: var(--accent);
            color: #ffffff;
            font: inherit;
            font-weight: 600;
            cursor: pointer;
        }
        button:hover:not(:disabled) {
            background: var(--accent-hover);
        }
        button:disabled {
            background: var(--disabled-bg);
            color: var(--disabled-ink);
            cursor: not-allowed;
        }
        .code-block {
            display: flex;
            flex-direction: column;
            gap: 0.25rem;
            margin: 1.5rem 0 0;
            padding: 1rem 1.1rem;
            border: 1px solid var(--line);
            border-radius: 8px;
            background: #f0ebe2;
        }
        .code-label {
            color: var(--muted);
            font-size: 0.875rem;
        }
        .code {
            font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
            font-size: 1.5rem;
            letter-spacing: 0.06em;
        }
        footer {
            margin-top: 2rem;
            color: var(--muted);
            font-size: 0.85rem;
        }
        footer p {
            margin: 0;
        }
        .countdown-panel {
            display: flex;
            flex-wrap: wrap;
            align-items: baseline;
            gap: 0.35rem 0.75rem;
            margin-top: 0.75rem;
            padding: 0.65rem 0.85rem;
            border: 1px solid var(--line);
            border-radius: 8px;
            background: var(--surface);
        }
        .countdown-label {
            color: var(--muted);
            font-size: 0.9rem;
        }
        .countdown {
            font-variant-numeric: tabular-nums;
            font-weight: 600;
        }
        .closed {
            color: var(--error-ink);
            font-weight: 600;
        }
        @media (min-width: 40rem) {
            button {
                width: auto;
            }
        }
    </style>
    @if (file_exists(public_path('build/manifest.json')) || file_exists(public_path('hot')))
        @vite(['resources/js/app.js'])
    @endif
</head>
<body>
    <div class="page">
        <header>
            <p class="brand">{{ $eventName }}</p>
            <h1>{{ $isRegistered ? 'Registration confirmed' : 'Invitation registration' }}</h1>
            @if ($eventDateDisplay !== null)
                <p class="meta">Event date: <time datetime="{{ $eventDate }}">{{ $eventDateDisplay }}</time></p>
            @endif
            @if (! $isRegistered && $resolution->deadlineAt !== null)
                <p class="meta">Registration closes: <time datetime="{{ $resolution->deadlineAt->toIso8601String() }}">{{ $resolution->deadlineAt->format('F j, Y, H:i T') }}</time></p>
                <div class="countdown-panel">
                    <span class="countdown-label">Time remaining</span>
                    <div
                        data-countdown-root
                        data-target-date="{{ $resolution->deadlineAt->toIso8601String() }}"
                        data-server-now="{{ now()->toIso8601String() }}"
                    ></div>
                </div>
            @endif
        </header>

        <main>
            @if ($isRegistered)
                <section class="panel" aria-labelledby="confirmation-heading">
                    <h2 id="confirmation-heading">You are registered</h2>
                    <p class="lede">Your invitation has already been used. Keep this registration code for your records.</p>
                    <p class="code-block">
                        <span class="code-label">Registration code</span>
                        <strong class="code">{{ $resolution->registration->registration_code }}</strong>
                    </p>
                    <p class="hint">This page is read only. Contact the organizer if you need to correct your details.</p>
                </section>
            @else
                @if ($errors->any())
                    <div class="notice" role="alert">
                        @foreach ($errors->all() as $error)
                            <p>{{ $error }}</p>
                        @endforeach
                    </div>
                @endif

                <section class="panel" aria-labelledby="registration-heading">
                    <h2 id="registration-heading">Your registration</h2>
                    <p class="lede">Confirm your details below.</p>

                    {{-- TODO(REG-005/006): enable submission once validation and registration service land. --}}
                    <form method="POST">
                        @csrf

                        <div class="field">
                            <label for="invitee-email">Invited email</label>
                            <input id="invitee-email" type="email" value="{{ $resolution->invitation->email }}" readonly aria-readonly="true" autocomplete="off">
                            <p class="hint">This email comes from your invitation and cannot be changed.</p>
                        </div>

                        <div class="field">
                            <label for="full_name">Full name</label>
                            <input id="full_name" name="full_name" type="text" value="{{ old('full_name') }}" required autocomplete="name">
                        </div>

                        <div class="field">
                            <label for="birth_date">Date of birth</label>
                            <input id="birth_date" name="birth_date" type="date" value="{{ old('birth_date') }}" required autocomplete="bday">
                        </div>

                        @if ($genderOptions->isNotEmpty())
                            <fieldset aria-describedby="gender-hint">
                                <legend>Gender</legend>
                                <div class="options">
                                    @foreach ($genderOptions as $option)
                                        <label class="option" for="gender-option-{{ $option->id }}">
                                            <input
                                                id="gender-option-{{ $option->id }}"
                                                name="gender_option_id"
                                                type="radio"
                                                value="{{ $option->id }}"
                                                @checked((string) old('gender_option_id') === (string) $option->id)
                                                required
                                            >
                                            <span>{{ $option->label }}</span>
                                        </label>
                                    @endforeach
                                </div>
                                <p class="hint" id="gender-hint">Choose one option from the approved list.</p>
                            </fieldset>
                        @else
                            <p class="hint">Gender options are currently unavailable. Contact the organizer if this persists.</p>
                        @endif

                        <div class="field">
                            <label for="designer-search">Favorite designers</label>
                            <input type="search" id="designer-search" placeholder="Search designers…" autocomplete="off">
                            <p class="hint" id="designer-hint">Select one or more designers you follow. Your selection will be saved when registration submission is enabled.</p>
                            <div id="designer-list" class="designer-list" role="group" aria-labelledby="designer-hint">
                                @foreach ($designers as $designer)
                                    <label class="designer-option" for="designer-{{ $designer->id }}">
                                        <input type="checkbox" name="designers[]" value="{{ $designer->id }}" id="designer-{{ $designer->id }}">
                                        <span>{{ $designer->name }}</span>
                                    </label>
                                @endforeach
                                @if ($designers->isEmpty())
                                    <p class="hint">No designers available at the moment.</p>
                                @endif
                            </div>
                        </div>

                        <button type="submit">Submit registration</button>
                    </form>
                </section>
            @endif
        </main>

        <footer>
            <p>{{ $eventName }} invitation registration</p>
        </footer>
    </div>

    <script>
        (function () {
            var search = document.getElementById('designer-search');
            if (!search) {
                return;
            }

            var options = document.querySelectorAll('#designer-list .designer-option');

            search.addEventListener('input', function () {
                var term = search.value.toLowerCase();
                options.forEach(function (option) {
                    option.style.display = option.textContent.toLowerCase().includes(term) ? '' : 'none';
                });
            });
        })();
    </script>
</body>
</html>
