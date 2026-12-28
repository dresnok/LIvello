<?php
// Livello: lokalny katalog dźwięków. Dane użytkownika nie należą do manifestu aktualizacji.
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

const MAX_AUDIO_BYTES = 20 * 1024 * 1024;
const USER_GROUP = 'mojepliki';

function result(array $value, int $status = 200): void {
    http_response_code($status);
    echo json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}
function reject(string $message, int $status = 400): void {
    result(['error' => $message], $status);
}
function keyPath(string $path): string {
    $path = rtrim(str_replace('\\', '/', $path), '/');
    return DIRECTORY_SEPARATOR === '\\' ? strtolower($path) : $path;
}
function safeComponent(string $s): bool {
    return $s !== '' && strlen($s) <= 240 && preg_match('//u', $s) === 1
        && substr($s, 0, 1) !== '.' && rtrim($s, ". ") === $s
        && strpbrk($s, '<>:"/\\|?*') === false
        && !preg_match('/[\x00-\x1F\x7F]/', $s)
        && !preg_match('/^(CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])(\.|$)/i', $s);
}
function audioName(string $s): bool {
    return safeComponent($s) && preg_match('/\.(mp3|wav)$/i', $s) === 1;
}
function isDirect(string $path): bool {
    $real = realpath($path);
    return $real !== false && !is_link($path) && keyPath($real) === keyPath($path);
}
function directory(string $path): void {
    if (!is_dir($path) && !@mkdir($path, 0775, false) && !is_dir($path)) {
        throw new RuntimeException('Nie można utworzyć katalogu dźwięków.');
    }
    clearstatcache(true, $path);
    if (!is_dir($path) || !isDirect($path)) throw new RuntimeException('Niedozwolony katalog dźwięków.');
}
function defaultAudioFiles(string $root): array {
    $out = [];
    if (!is_dir($root) || !isDirect($root)) return $out;
    foreach (scandir($root) ?: [] as $name) {
        if (!audioName($name)) continue;
        $file = $root . DIRECTORY_SEPARATOR . $name;
        if (is_file($file) && isDirect($file)) $out[] = $name;
    }
    return $out;
}
function groups(string $root): array {
    $out = [];
    foreach (scandir($root) ?: [] as $group) {
        if (!safeComponent($group)) continue;
        $dir = $root . DIRECTORY_SEPARATOR . $group;
        if (!is_dir($dir) || !isDirect($dir)) continue;
        $files = [];
        foreach (scandir($dir) ?: [] as $file) {
            if (!audioName($file)) continue;
            $p = $dir . DIRECTORY_SEPARATOR . $file;
            if (is_file($p) && isDirect($p)) $files[] = $file;
        }
        $out[] = ['name' => $group, 'files' => $files];
    }
    return $out;
}
// Domyślne multimedia są zwykłymi plikami w public/alarm-media
// (po wdrożeniu www/alarm-media). Odczytujemy także podfoldery.
function mediaFiles(string $root): array {
    $out = [];
    if (!is_dir($root) || !isDirect($root)) return $out;
    $pending = [['dir' => $root, 'relative' => '']];
    while ($pending) {
        $current = array_pop($pending);
        foreach (scandir($current['dir']) ?: [] as $name) {
            if (!safeComponent($name)) continue;
            $file = $current['dir'] . DIRECTORY_SEPARATOR . $name;
            if (!isDirect($file)) continue;
            $relative = $current['relative'] === '' ? $name : $current['relative'] . '/' . $name;
            if (is_dir($file)) {
                $pending[] = ['dir' => $file, 'relative' => $relative];
            } elseif (is_file($file) && preg_match('/\.(jpe?g|png|webp|mp4|webm)$/i', $name)) {
                $out[] = $relative;
            }
        }
    }
    return $out;
}

try {
    // Żądania wyłącznie z lokalnego hosta. Brak CORS oraz wymagany nagłówek niestandardowy
    // chronią operacje zapisu/usunięcia przed obcymi stronami WWW.
    $host = strtolower($_SERVER['HTTP_HOST'] ?? '');
    if (!preg_match('/^(localhost|127\.0\.0\.1)(:\d{1,5})?$/', $host)) reject('Dostęp tylko lokalny.', 403);
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    if (!in_array($method, ['GET', 'PUT', 'DELETE'], true)) reject('Niedozwolona metoda.', 405);
    if ($method !== 'GET') {
        $origin = strtolower($_SERVER['HTTP_ORIGIN'] ?? '');
        if (($_SERVER['HTTP_X_LIVELLO_SOUNDS'] ?? '') !== '1' ||
            ($origin !== '' && $origin !== 'http://' . $host && $origin !== 'https://' . $host)) {
            reject('Niedozwolone żądanie.', 403);
        }
    }
    $webRoot = realpath(__DIR__ . '/..');
    if ($webRoot === false || !is_dir($webRoot)) throw new RuntimeException('Brak katalogu strony.');
    $root = $webRoot . DIRECTORY_SEPARATOR . 'alarm-sounds';
    directory($root);
    $mine = $root . DIRECTORY_SEPARATOR . USER_GROUP;
    directory($mine);

    if ($method === 'GET') {
        result([
            'groups' => groups($root),
            'defaultFiles' => defaultAudioFiles($webRoot . DIRECTORY_SEPARATOR . 'default-files'),
            'media' => mediaFiles($webRoot . DIRECTORY_SEPARATOR . 'alarm-media')
        ]);
    }

    $name = $_GET['name'] ?? '';
    if (!is_string($name) || !audioName($name)) reject('Dozwolone są wyłącznie nazwy plików MP3 i WAV.');
    $dest = $mine . DIRECTORY_SEPARATOR . $name;

    if ($method === 'DELETE') {
        if (!is_file($dest) || !isDirect($dest)) reject('Nie znaleziono pliku.', 404);
        if (!@unlink($dest)) reject('Nie można usunąć pliku. Może być używany.', 409);
        result(['ok' => true]);
    }

    $length = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
    if ($length > MAX_AUDIO_BYTES) reject('Maksymalny rozmiar to 20 MB.', 413);
    if (file_exists($dest) || is_link($dest)) reject('Plik o tej nazwie już istnieje.', 409);
    // PUT z surową zawartością omija limity formularza multipart PHP; limit 20 MB sprawdzamy sami.
    $input = fopen('php://input', 'rb');
    if (!$input) reject('Nie można odczytać pliku.', 400);
    $data = stream_get_contents($input, MAX_AUDIO_BYTES + 1);
    fclose($input);
    if ($data === false || strlen($data) === 0) reject('Plik jest pusty.', 400);
    if (strlen($data) > MAX_AUDIO_BYTES) reject('Maksymalny rozmiar to 20 MB.', 413);
    $output = @fopen($dest, 'xb');
    if (!$output) reject('Nie można zapisać pliku (sprawdź nazwę i uprawnienia).', 409);
    $written = fwrite($output, $data);
    fclose($output);
    if ($written !== strlen($data)) {
        @unlink($dest);
        reject('Nie udało się zapisać całego pliku.', 500);
    }
    result(['ok' => true, 'name' => $name], 201);
} catch (Throwable $e) {
    error_log('[Livello alarm-sounds] ' . $e->getMessage());
    reject('Nie udało się odczytać lub zapisać katalogu dźwięków. Sprawdź uprawnienia do alarm-sounds.', 500);
}
