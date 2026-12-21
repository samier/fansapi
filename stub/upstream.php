<?php

/*
 * Local stand-in for the upstream API, for the workload and manual checks. Run it with several workers:
 *   PHP_CLI_SERVER_WORKERS=12 php -S 127.0.0.1:8099 stub/upstream.php
 *
 * It keeps its own request log, so attempts are counted by the upstream and not by the code under test.
 */
$dir = getenv('STUB_DIR') ?: sys_get_temp_dir().'/profile-stub';
@mkdir($dir, 0777, true);
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

$send = function (int $status, ?array $json = null) use ($dir, $path): never {
    file_put_contents("{$dir}/requests.log", json_encode([
        'at' => microtime(true), 'profile' => basename($path), 'status' => $status,
    ])."\n", FILE_APPEND | LOCK_EX);
    http_response_code($status);
    header('Content-Type: application/json');
    exit($json === null ? '' : json_encode($json));
};

if ($path === '/_reset') { // ?limit_for=10 : the "busy" account is rate limited for this many seconds
    array_map('unlink', glob("{$dir}/*"));
    file_put_contents("{$dir}/limited_until", (string) (microtime(true) + (float) ($_GET['limit_for'] ?? 0)));
    exit('ok');
}
if ($path === '/_requests') {
    exit(@file_get_contents("{$dir}/requests.log") ?: '');
}

$username = rawurldecode(basename($path));

if (str_starts_with($path, '/api/profiles/')) { // the shape documented by OnlyFansAPI
    if (! str_starts_with($_SERVER['HTTP_AUTHORIZATION'] ?? '', 'Bearer ')) {
        $send(401, ['error' => 'Unauthenticated']);
    }
    $fixture = json_decode(file_get_contents(__DIR__.'/../tests/Fixtures/onlyfansapi-profile.json'), true);
    $username === $fixture['data']['username'] ? $send(200, $fixture) : $send(404, ['error' => 'Not Found']);
}

$number = (int) preg_replace('/\D/', '', $username);

if (str_starts_with($username, 'busy')) {
    if (microtime(true) < (float) @file_get_contents("{$dir}/limited_until")) {
        usleep(500_000);
        $send(429); // no Retry-After
    }
    usleep((int) (getenv('STUB_BUSY_MS') ?: 50) * 1000); // STUB_BUSY_MS: slower upstream for saturation measurements
    $send(200, ['profile' => ['username' => $username, 'likes' => 200000 + $number], 'revision' => 11]);
}
if ($username === 'huge') {
    header('Content-Type: application/json');
    echo '{"likes":1,"revision":99,"about":"';
    for ($i = 0; $i < 50 * 16; $i++) { // 50 MB
        echo str_repeat('x', 65536);
        flush();
    }
    exit('"}');
}
if ($username === 'slow') {
    sleep(10);
}
if ($username === 'cutoff') { // an error whose body stops early, the way a dying proxy sends it
    http_response_code(500);
    header('Content-Length: 5000');
    header('Connection: close');
    exit('upstream-body-fragment');
}
if ($username === 'quiet03' && ! file_exists("{$dir}/quiet03.seen")) {
    touch("{$dir}/quiet03.seen");
    $send(500); // fails once, with an empty body
}
if ($username === 'quiet06') {
    $send(200, ['profile' => ['username' => $username], 'revision' => 11]); // likes is always missing
}

usleep(50_000);
$likes = 121000 + $number;
$number % 2
    ? $send(200, ['username' => $username, 'likes' => $likes, 'revision' => 11])
    : $send(200, ['profile' => ['username' => $username, 'likes' => $likes], 'revision' => 11]);
