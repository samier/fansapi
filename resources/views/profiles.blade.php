<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Profiles</title>
    <style>
        body { font: 15px/1.5 system-ui, sans-serif; max-width: 1100px; margin: 2rem auto; padding: 0 1rem; color: #1d2430; }
        form { display: inline-flex; gap: .5rem; margin: 0 1.5rem 1rem 0; }
        input, button { font: inherit; padding: .4rem .7rem; border: 1px solid #b9c0cb; border-radius: 6px; }
        button { background: #1d2430; color: #fff; cursor: pointer; }
        .scroll { overflow-x: auto; }
        table { border-collapse: collapse; width: 100%; }
        th, td { text-align: left; padding: .5rem .8rem .5rem 0; border-bottom: 1px solid #dfe3e9; vertical-align: top; }
        small { color: #5c6675; display: block; }
        .bad { color: #a32222; } .note { background: #eef3fb; padding: .5rem .8rem; border-radius: 6px; }
    </style>
</head>
<body>
    <h1>Profiles</h1>
    @if (session('status')) <p class="note">{{ session('status') }}</p> @endif
    @error('profile') <p class="bad">{{ $message }}</p> @enderror

    <form method="post" action="/refresh">
        @csrf
        <input name="profile" aria-label="Profile name or URL" placeholder="Name or profile URL" required>
        <button>Fetch</button>
    </form>
    <form method="get" action="/">
        <input name="q" type="search" aria-label="Search" placeholder="Search" value="{{ $search }}">
        <button>Search</button>
    </form>
    <a href="/horizon">Horizon</a>

    <div class="scroll">
    <table>
        <tr><th>Profile</th><th>Likes</th><th>Posts / photos / videos</th><th>Last success</th><th>Last attempt</th><th>Last failure</th><th>Next refresh</th></tr>
        @forelse ($profiles as $p)
            <tr>
                <td>{{ $p->name ?? $p->username }} <small>{{ '@'.$p->username }} · account {{ $p->account->name }}</small></td>
                <td>{{ $p->likes === null ? 'not fetched' : number_format($p->likes) }} <small>revision {{ $p->revision ?? '–' }}</small></td>
                <td>{{ $p->posts_count ?? '–' }} / {{ $p->photos_count ?? '–' }} / {{ $p->videos_count ?? '–' }}</td>
                <td>{{ $p->last_success_at?->diffForHumans() ?? 'never' }}</td>
                <td>{{ $p->last_attempt_at?->diffForHumans() ?? 'never' }} <small>{{ $p->refresh_token ? 'pending' : $p->last_attempt_outcome }}</small></td>
                <td @class(['bad' => $p->consecutive_failures > 0])>{{ $p->last_failure_kind ?? 'none' }} <small>{{ $p->last_failure_message }}</small></td>
                <td>{{ $p->next_refresh_at?->diffForHumans() ?? 'when scheduled' }}</td>
            </tr>
        @empty
            <tr><td colspan="7">No profiles found.</td></tr>
        @endforelse
    </table>
    </div>
    <p>
        @if ($profiles->previousPageUrl()) <a href="{{ $profiles->previousPageUrl() }}">Previous</a> @endif
        @if ($profiles->hasMorePages()) <a href="{{ $profiles->nextPageUrl() }}">Next</a> @endif
    </p>
</body>
</html>
