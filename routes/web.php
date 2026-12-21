<?php

use App\Models\Profile;
use App\Refresh\ProfileStore;
use App\Refresh\RefreshDispatcher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// A local operator page with no login. Put authentication in front of it before exposing it anywhere.
Route::get('/', function (Request $request) {
    $search = trim((string) $request->query('q', ''));

    return view('profiles', [
        'search' => $search,
        'profiles' => Profile::search($search)->query(fn ($query) => $query->with('account'))->paginate(25)->withQueryString(),
    ]);
});

Route::post('/refresh', function (Request $request, ProfileStore $store, RefreshDispatcher $dispatcher) {
    $input = $request->validate(['profile' => 'required|string|max:200']);

    try {
        $profile = $store->register('default', $input['profile']);
    } catch (InvalidArgumentException $e) {
        return back()->withErrors(['profile' => $e->getMessage()]);
    }

    return redirect('/')->with('status', $dispatcher->request($profile)
        ? "{$profile->username}: refresh queued."
        : "{$profile->username}: a refresh is already pending.");
})->middleware('throttle:30,1');
