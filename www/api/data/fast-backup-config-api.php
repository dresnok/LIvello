<?php

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
date_default_timezone_set('Europe/Warsaw');

$configPath = __DIR__ . '/fast-backup-config.json';
// Ścieżka historii jest rozwiązywana według aktualnego system_paths.backup_dir.

$defaultPathSchedule = [
    'mode' => 'daily_once',
    'daily_once_time' => '21:00',
    'times' => ['08:00', '12:00', '22:00'],
    'every_n_days' => 2,
    'start_date' => date('Y-m-d'),
    'month_day' => 1,
];

$defaultConfig = [
    'enabled' => true,
    'theme' => 'paper',
    'backup_scope' => 'changed_only',

    'system_paths' => [
        'backup_dir' => 'c:/api',
    ],

    'paths' => [
        'scan' => [],
    ],
];

try {
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $action = (string)($_GET['action'] ?? '');

        if ($action === 'history') {
            $stored = readJson($configPath, $defaultConfig);
            $historyPath = resolveHistoryPath(is_array($stored) ? $stored : $defaultConfig);
            respond([
                'status' => 'ok',
                'history' => readJson($historyPath, []),
            ]);
        }

        $saved = readJson($configPath, $defaultConfig);

        $config = normalizeConfig(
            is_array($saved) ? $saved : [],
            $defaultConfig,
            $defaultPathSchedule
        );

        writeJsonAtomic($configPath, $config);

        respond([
            'status' => 'ok',
            'config' => $config,
        ]);
    }
	
	
	function validatePaths(array $data): never
{
    $paths = $data['paths'] ?? [];

    if (!is_array($paths)) {
        respond([
            'valid' => false,
            'message' => 'Nieprawidłowa lista ścieżek.',
        ], 400);
    }

    foreach ($paths as $item) {
        if (!is_array($item)) {
            continue;
        }

if (($item['enabled'] ?? true) !== true) {
    continue;
}

        $path = trim((string)($item['path'] ?? ''));

        if ($path === '') {
            respond([
                'valid' => false,
                'message' => 'Nie podano ścieżki skanowania.',
            ], 400);
        }

        $normalized = normalizeConfigPath($path);
        $projectRoot = dirname(__DIR__, 2);
        $projectRoot = rtrim(
            str_replace('\\', '/', realpath($projectRoot) ?: $projectRoot),
            '/'
        );

        if (
            !preg_match('/^[A-Za-z]:\//', $normalized) &&
            !str_starts_with($normalized, '/')
        ) {
            $normalized = $projectRoot . '/' . ltrim($normalized, '/');
        }

        if (!is_dir($normalized) || !is_readable($normalized)) {
            respond([
                'valid' => false,
                'message' => 'Nie znaleziono katalogu skanowania: ' . $path,
            ], 400);
        }
    }

    respond([
        'valid' => true,
        'message' => '',
    ]);
}

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (
            isset($_POST['action']) &&
            $_POST['action'] === 'upload_background'
        ) {
            uploadBackground();
        }

        $raw = file_get_contents('php://input');
        $data = json_decode($raw ?: '', true);

        if (!is_array($data)) {
            throw new RuntimeException('Nieprawidłowe dane JSON.');
        }

        if (($data['action'] ?? '') === 'cleanup_history') {
            $stored = readJson($configPath, $defaultConfig);
            $historyPath = resolveHistoryPath(is_array($stored) ? $stored : $defaultConfig);
            cleanupHistory($data, $historyPath);
        }

if (($data['action'] ?? '') === 'validate_paths') {
    validatePaths($data);
}


if (($data['action'] ?? '') === 'delete_backup_data') {
    deleteBackupData($data, $configPath, $defaultConfig);
}

        $config = normalizeConfig(
            $data,
            $defaultConfig,
            $defaultPathSchedule
        );

        writeJsonAtomic($configPath, $config);

        respond([
            'status' => 'saved',
            'message' => 'Konfiguracja została zapisana.',
            'config' => $config,
        ]);
    }

    respond([
        'status' => 'error',
        'message' => 'Niedozwolona metoda.',
    ], 405);

} catch (Throwable $e) {
    respond([
        'status' => 'error',
        'message' => $e->getMessage(),
    ], 500);
}

function deleteBackupData(
    array $data,
    string $configPath,
    array $defaultConfig
): never {
    $pathId = (string)($data['path_id'] ?? '');
    if (!preg_match('/^path_[a-zA-Z0-9_-]{6,64}$/', $pathId)) {
        throw new RuntimeException('Wybierz prawidłową ścieżkę backupu.');
    }

    $targets = $data['targets'] ?? null;
    $allowedTargets = ['locks', 'manifests', 'zips', 'history'];
    if (!is_array($targets) || $targets === []) {
        throw new RuntimeException('Nie wybrano elementów do usunięcia.');
    }
    foreach ($targets as $targetType) {
        if (!is_string($targetType) || !in_array($targetType, $allowedTargets, true)) {
            throw new RuntimeException('Nieprawidłowa opcja usuwania.');
        }
    }
    $targets = array_values(array_unique($targets));

    $stored = readJson($configPath, $defaultConfig);
    $config = is_array($stored) ? $stored : $defaultConfig;
    $selectedPath = null;
    foreach (($config['paths']['scan'] ?? []) as $item) {
        if (is_array($item) && ($item['id'] ?? '') === $pathId) {
            $selectedPath = $item;
            break;
        }
    }
    if ($selectedPath === null) {
        throw new RuntimeException('Wybrana ścieżka nie istnieje w konfiguracji.');
    }

    $configuredPath = trim(str_replace('\\', '/', (string)($selectedPath['path'] ?? '')));
    $createdDate = str_replace('-', '', (string)($selectedPath['created_date'] ?? ''));
    if ($configuredPath === '' || !preg_match('/^\d{8}$/', $createdDate)) {
        throw new RuntimeException('Nieprawidłowa ścieżka lub data utworzenia backupu.');
    }

    // Nazwa katalogu musi być identyczna jak w fast-backup.php (safeToken).
    $folderName = trim((string)preg_replace(
        '/[^a-zA-Z0-9_-]+/', '-', basename(rtrim($configuredPath, '/'))
    ), '-');
    if ($folderName === '') {
        throw new RuntimeException('Nie można ustalić katalogu backupu.');
    }

    $systemPaths = is_array($config['system_paths'] ?? null) ? $config['system_paths'] : [];
    $directory = trim(str_replace('\\', '/', (string)(
        $systemPaths['backup_dir'] ?? $defaultConfig['system_paths']['backup_dir']
    )));
    if ($directory === '') {
        $directory = (string)$defaultConfig['system_paths']['backup_dir'];
    }
    $projectRoot = rtrim(str_replace('\\', '/', dirname(__DIR__, 2)), '/');
    $backupDir = preg_match('/^[A-Za-z]:\//', $directory) || str_starts_with($directory, '/')
        ? rtrim($directory, '/')
        : $projectRoot . '/' . trim($directory, '/');

    // Nie pozwalamy kasować niczego przy nieprawidłowym katalogu bazowym.
    $backupReal = realpath($backupDir);
    if ($backupReal === false || !is_dir($backupReal)) {
        throw new RuntimeException('Katalog bazowy backupów nie istnieje.');
    }
    $backupReal = rtrim(str_replace('\\', '/', $backupReal), '/');
    $protectedDataDir = rtrim(str_replace('\\', '/', realpath(__DIR__) ?: __DIR__), '/');

    $folder = $createdDate . '-' . $folderName . '-' . $pathId;
    $backupFolder = $backupReal . '/' . $folder;
    $removed = [];

    if (is_link($backupFolder)) {
        throw new RuntimeException('Odmowa usuwania: katalog backupu jest dowiązaniem symbolicznym.');
    }
    if (is_dir($backupFolder)) {
        $folderReal = realpath($backupFolder);
        $folderReal = $folderReal === false ? '' : rtrim(str_replace('\\', '/', $folderReal), '/');
        if (
            $folderReal === '' ||
            dirname($folderReal) !== $backupReal ||
            basename($folderReal) !== $folder ||
            $folderReal === $protectedDataDir ||
            str_starts_with($folderReal . '/', $protectedDataDir . '/')
        ) {
            throw new RuntimeException('Odmowa usuwania: niebezpieczna ścieżka katalogu backupu.');
        }
    }

    if (in_array('locks', $targets, true)) {
        deleteBackupSubdirectory($backupFolder, 'locks');
        $removed[] = 'blokady';
    }

    if (in_array('manifests', $targets, true)) {
        deleteBackupSubdirectory($backupFolder, 'manifest');
        // Zgodność ze starszą strukturą manifestów, jeśli występuje.
        deleteBackupSubdirectory($backupFolder, 'manifests');
        deleteBackupFile($backupFolder, 'manifest.html');
        $removed[] = 'manifest JSON i HTML';
    }

    if (in_array('zips', $targets, true)) {
        deleteBackupSubdirectory($backupFolder, 'zips');
        // Przyszły format: zwykłe pliki w katalogu backups/.
        deleteBackupSubdirectory($backupFolder, 'backups');
        $removed[] = 'zapisane kopie';
    }

    if (in_array('history', $targets, true)) {
        deleteBackupFile($backupFolder, 'history.html');
        // Globalna historia JSON jest współdzielona przez wszystkie ścieżki.
        // Usuwamy jedynie wpisy odpowiadające wybranemu path_id.
        $historyPath = resolveHistoryPath($config);
        $history = readJson($historyPath, []);
        if (!is_array($history)) {
            $history = [];
        }
        $filtered = array_values(array_filter(
            $history,
            static fn($entry): bool => !is_array($entry)
                || (string)($entry['path_id'] ?? '') !== $pathId
        ));
        if (count($filtered) !== count($history)) {
            writeJsonAtomic($historyPath, $filtered);
        }
        $removed[] = 'historia wybranej ścieżki';
    }

    respond([
        'status' => 'saved',
        'message' => 'Usunięto: ' . implode(', ', $removed) . '. Katalog główny backupu pozostał bez zmian.',
        'path_id' => $pathId,
        'targets' => $targets,
    ]);
}

/** Usuwa wyłącznie ściśle wskazany podkatalog wewnątrz wybranego backupu. */
function deleteBackupSubdirectory(string $backupFolder, string $name): void
{
    if (!in_array($name, ['locks', 'manifest', 'manifests', 'zips', 'backups'], true)) {
        throw new RuntimeException('Niedozwolona nazwa katalogu do usunięcia.');
    }
    if (!is_dir($backupFolder) || is_link($backupFolder)) {
        return;
    }
    $directory = $backupFolder . '/' . $name;
    if (is_link($directory)) {
        throw new RuntimeException('Odmowa usuwania dowiązania: ' . $name);
    }
    if (!file_exists($directory)) {
        return;
    }
    if (!is_dir($directory)) {
        throw new RuntimeException('Oczekiwano katalogu: ' . $name);
    }
    deleteBackupTree($directory, $directory);
}

/** Nigdy nie podąża za dowiązaniami symbolicznymi ani junctions. */
function deleteBackupTree(string $directory, string $root): void
{
    $rootReal = realpath($root);
    $currentReal = realpath($directory);
    if ($rootReal === false || $currentReal === false ||
        ($currentReal !== $rootReal && !str_starts_with(
            str_replace("\\", "/", $currentReal) . "/",
            rtrim(str_replace("\\", "/", $rootReal), "/") . "/"
        ))) {
        throw new RuntimeException("Odmowa usuwania: katalog wychodzi poza zakres backupu.");
    }
    if (is_link($directory)) {
        throw new RuntimeException('Odmowa usuwania dowiązania symbolicznego.');
    }
    $iterator = new FilesystemIterator($directory, FilesystemIterator::SKIP_DOTS);
    foreach ($iterator as $entry) {
        $path = $entry->getPathname();
        if ($entry->isLink()) {
            throw new RuntimeException('W katalogu znajduje się dowiązanie: ' . $path);
        }
        if ($entry->isDir()) {
            deleteBackupTree($path, $root);
        } elseif (!unlink($path)) {
            throw new RuntimeException('Nie można usunąć pliku: ' . $path);
        }
    }
    if (!rmdir($directory)) {
        throw new RuntimeException('Nie można usunąć katalogu: ' . $directory);
    }
}

function deleteBackupFile(string $backupFolder, string $name): void
{
    if (!in_array($name, ['manifest.html', 'history.html'], true)) {
        throw new RuntimeException('Niedozwolona nazwa pliku do usunięcia.');
    }
    if (!is_dir($backupFolder) || is_link($backupFolder)) {
        return;
    }
    $file = $backupFolder . '/' . $name;
    if (is_link($file)) {
        throw new RuntimeException('Odmowa usuwania dowiązania: ' . $name);
    }
    if (is_file($file) && !unlink($file)) {
        throw new RuntimeException('Nie można usunąć pliku: ' . $file);
    }
}

function safeBackupFolderToken(string $value): string
{
    $value = trim($value);

    $value = preg_replace(
        '/[^a-zA-Z0-9._-]+/',
        '-',
        $value
    ) ?? '';

    return trim($value, '-_.');
}

/** Wspólna z fast-backup.php lokalizacja historii po zmianie katalogu wynikowego. */
function resolveHistoryPath(array $config): string
{
    // Endpoint znajduje się w api/data/; nie używamy backup_dir
    // do lokalizowania technicznego pliku historii.
    return __DIR__ . '/backup_history.json';
}

function normalizeConfigPath(string $path): string
{
    $path = trim($path);

    if ($path === '') {
        return '';
    }

    $path = str_replace('\\', '/', $path);

    $path = preg_replace(
        '#/+#',
        '/',
        $path
    ) ?? $path;

    if (
        preg_match(
            '/^([a-zA-Z]):(\/.*)?$/',
            $path,
            $match
        )
    ) {
        $drive = strtoupper($match[1]);
        $rest = $match[2] ?? '';
        $path = $drive . ':' . $rest;
    }

    if (preg_match('/^[A-Za-z]:\/$/', $path)) {
        return $path;
    }

    if ($path === '/') {
        return '/';
    }

    return rtrim($path, '/');
}

function normalizeConfig(
    array $data,
    array $default,
    array $pathDefaults
): array {
    $scanInput = $data['paths']['scan'] ?? [];

    if (!is_array($scanInput)) {
        $scanInput = [];
    }

    $normalizedScan = [];
    $usedIds = [];

    foreach ($scanInput as $item) {
        if (!is_array($item)) {
            continue;
        }

        $id = normalizePathId(
            (string)($item['id'] ?? '')
        );

        if (
            $id === '' ||
            isset($usedIds[$id])
        ) {
            $id = generateUniquePathId($usedIds);
        }

        $usedIds[$id] = true;

        $path = normalizeConfiguredPath(
            (string)($item['path'] ?? '')
        );


$label = trim(
    (string)($item['label'] ?? '')
);

if (mb_strlen($label) > 60) {
    $label = mb_substr($label, 0, 60);
}

        $mode = normalizeMode(
            (string)($item['mode'] ?? $pathDefaults['mode'])
        );

        $times = normalizeTimes(
            $item['times'] ?? $pathDefaults['times'],
            $pathDefaults['times']
        );

        $dailyOnceTime = normalizeOptionalTime(
            (string)(
                $item['daily_once_time']
                ?? $pathDefaults['daily_once_time']
            )
        );

        $everyNDays = clampInt(
            $item['every_n_days']
            ?? $pathDefaults['every_n_days'],
            1,
            365
        );

        $startDate = normalizeDate(
            (string)(
                $item['start_date']
                ?? $pathDefaults['start_date']
            )
        );

        $monthDay = clampInt(
            $item['month_day']
            ?? $pathDefaults['month_day'],
            1,
            31
        );

$itemFilters = is_array($item['file_filters'] ?? null)
    ? $item['file_filters']
    : [];

$itemIncludeExtensions = trim(
    (string)($itemFilters['include_extensions'] ?? '')
);

// Puste pole oznacza wszystkie pliki; historyczne '*' normalizujemy do pustej wartości.
if ($itemIncludeExtensions === '*') {
    $itemIncludeExtensions = '';
}

$itemExcludeExtensions = trim(
    (string)($itemFilters['exclude_extensions'] ?? '')
);

$itemExcludeDirectories =
    $itemFilters['exclude_directories'] ?? [];

if (is_string($itemExcludeDirectories)) {
    $itemExcludeDirectories = preg_split(
        '/\r\n|\r|\n/',
        $itemExcludeDirectories
    ) ?: [];
}

if (!is_array($itemExcludeDirectories)) {
    $itemExcludeDirectories = [];
}

// Limity rozmiaru (MB = 1024 * 1024 bajtów), osobno dla każdej ścieżki.
$maxScanSizeEnabled = (bool)($itemFilters['max_scan_size_enabled'] ?? false);
$maxScanSizeMb = clampInt($itemFilters['max_scan_size_mb'] ?? 500, 1, 4095);
$maxTotalBackupSizeEnabled = (bool)($itemFilters['max_total_backup_size_enabled'] ?? false);
$maxTotalBackupSizeMb = clampInt($itemFilters['max_total_backup_size_mb'] ?? 50, 1, 4095);
        $normalizedScan[] = [
            'id' => $id,
            'path' => $path,
			'created_date' => normalizeDate(
    (string)($item['created_date'] ?? date('Y-m-d'))
),
'file_filters' => [
    'include_extensions' => $itemIncludeExtensions,
    'exclude_extensions' => $itemExcludeExtensions,
    'exclude_directories' => $itemExcludeDirectories,
    'max_scan_size_enabled' => $maxScanSizeEnabled,
    'max_scan_size_mb' => $maxScanSizeMb,
    'max_total_backup_size_enabled' => $maxTotalBackupSizeEnabled,
    'max_total_backup_size_mb' => $maxTotalBackupSizeMb,
],
            'backup_storage_mode' => in_array(($item['backup_storage_mode'] ?? 'files'), ['files', 'zip', 'auto'], true)
                ? ($item['backup_storage_mode'] ?? 'files')
                : 'files',
            'zip_threshold_mb' => clampInt($item['zip_threshold_mb'] ?? 90, 1, 4095),
            'backup_file_order' => in_array(($item['backup_file_order'] ?? 'small_first'), ['small_first', 'large_first'], true)
                ? ($item['backup_file_order'] ?? 'small_first')
                : 'small_first',
			'enabled' => (bool)($item['enabled'] ?? true),
            'recursive' => (bool)($item['recursive'] ?? true),
			'label' => $label,
            'mode' => $mode,
            'daily_once_time' => $dailyOnceTime,
            'times' => $times,
            'every_n_days' => $everyNDays,
            'start_date' => $startDate,
            'month_day' => $monthDay,
        ];
    }

    $systemPaths = is_array($data['system_paths'] ?? null)
        ? $data['system_paths']
        : [];

    $backupDir = normalizeConfigPath(
        (string)(
            $systemPaths['backup_dir']
            ?? $default['system_paths']['backup_dir']
        )
    );

    if ($backupDir === '') {
        $backupDir = $default['system_paths']['backup_dir'];
    }

    $theme = (string)($data['theme'] ?? 'paper');

    if (!in_array($theme, ['paper', 'clean'], true)) {
        $theme = 'paper';
    }

    $backupScope = (string)(
        $data['backup_scope']
        ?? 'changed_only'
    );

    if (!in_array($backupScope, ['changed_only', 'full'], true)) {
        $backupScope = 'changed_only';
    }

    return [
        'enabled' => (bool)($data['enabled'] ?? true),
        'theme' => $theme,
        'backup_scope' => $backupScope,

        'system_paths' => [
            'backup_dir' => $backupDir,
        ],

        'paths' => [
            'scan' => $normalizedScan,
        ],
    ];
}

function normalizeMode(string $mode): string
{
    return in_array(
        $mode,
        [
            'daily_once',
            'daily_times',
            'every_n_days',
            'monthly',
        ],
        true
    )
        ? $mode
        : 'daily_once';
}

function normalizeTimes(mixed $times, array $fallback): array
{
    if (!is_array($times)) {
        $times = $fallback;
    }

    $result = [];

    foreach ($times as $time) {
        $normalized = normalizeOptionalTime(
            (string)$time
        );

        if (
            $normalized !== '' &&
            !in_array($normalized, $result, true)
        ) {
            $result[] = $normalized;
        }
    }

    if ($result === []) {
        $result = $fallback;
    }

    sort($result);

    return array_values($result);
}

function normalizeOptionalTime(string $time): string
{
    $time = trim($time);

    if ($time === '') {
        return '';
    }

    if (
        !preg_match(
            '/^(\d{2}):(\d{2})$/',
            $time,
            $match
        )
    ) {
        return '';
    }

    $hour = (int)$match[1];
    $minute = (int)$match[2];

    if (
        $hour > 23 ||
        $minute > 59
    ) {
        return '';
    }

    return sprintf(
        '%02d:%02d',
        $hour,
        $minute
    );
}

function normalizeDate(string $date): string
{
    $date = trim($date);

    $parsed = DateTimeImmutable::createFromFormat(
        '!Y-m-d',
        $date
    );

    if (
        $parsed &&
        $parsed->format('Y-m-d') === $date
    ) {
        return $date;
    }

    return date('Y-m-d');
}

function clampInt(
    mixed $value,
    int $min,
    int $max
): int {
    return max(
        $min,
        min(
            $max,
            (int)$value
        )
    );
}

function normalizeConfiguredPath(string $path): string
{
    return normalizeConfigPath($path);
}

function normalizePathId(string $id): string
{
    $id = trim($id);

    return preg_match(
        '/^path_[a-zA-Z0-9_-]{6,64}$/',
        $id
    )
        ? $id
        : '';
}

function generateUniquePathId(array $usedIds): string
{
    do {
        $id = 'path_' . bin2hex(
            random_bytes(6)
        );
    } while (isset($usedIds[$id]));

    return $id;
}

function cleanupHistory(
    array $data,
    string $historyPath
): never {
    $enabled = (bool)(
        $data['enabled']
        ?? false
    );

    $value = max(
        0,
        (int)(
            $data['value']
            ?? 0
        )
    );

    $unit = (string)(
        $data['unit']
        ?? 'days'
    );

    $history = readJson(
        $historyPath,
        []
    );

    $history = is_array($history)
        ? $history
        : [];

    if (!$enabled) {
        respond([
            'status' => 'saved',
            'message' => 'Czyszczenie historii jest wyłączone.',
            'history' => $history,
        ]);
    }

    if (
        !in_array(
            $unit,
            ['days', 'months'],
            true
        )
    ) {
        throw new RuntimeException(
            'Nieprawidłowa jednostka czasu.'
        );
    }

    // Wartość 0 oznacza wyczyszczenie wszystkich wpisów historii.
    // Pozostałe wartości zachowują wpisy nowsze niż wskazany okres.
    if ($value === 0) {
        $history = [];
    } else {
        $limit = strtotime('-' . $value . ' ' . $unit);

        if ($limit === false) {
            throw new RuntimeException('Nie można obliczyć okresu historii.');
        }

        $history = array_values(array_filter(
            $history,
            static function ($item) use ($limit): bool {
                if (!is_array($item)) {
                    return false;
                }

                $timestamp = strtotime((string)($item['date'] ?? ''));

                // Wpisy z błędną datą pozostają do ręcznego wyczyszczenia (0).
                return $timestamp === false || $timestamp >= $limit;
            }
        ));
    }

    writeJsonAtomic(
        $historyPath,
        $history
    );

    respond([
        'status' => 'saved',
        'message' => $value === 0
            ? 'Wyczyszczono całą historię backupu.'
            : 'Usunięto wpisy starsze niż wybrany okres.',
        'history' => $history,
    ]);
}

function uploadBackground(): never
{
    if (
        !isset($_FILES['image']) ||
        $_FILES['image']['error'] !== UPLOAD_ERR_OK
    ) {
        throw new RuntimeException('Nie udało się przesłać obrazu.');
    }

    $tmp = $_FILES['image']['tmp_name'];
    $imageInfo = @getimagesize($tmp);

    $extensions = [
        IMAGETYPE_JPEG => 'jpg',
        IMAGETYPE_PNG => 'png',
        IMAGETYPE_WEBP => 'webp',
    ];

    $imageType = is_array($imageInfo) ? ($imageInfo[2] ?? null) : null;

    if ($imageType === null || !isset($extensions[$imageType])) {
        throw new RuntimeException(
            'Dozwolone formaty: JPG, JPEG, JFIF, PNG, WEBP.'
        );
    }

    // JPEG i JFIF korzystają z tego samego formatu obrazu.
    $filename = 'fast-backup-background.' . $extensions[$imageType];
    $target = __DIR__ . '/' . $filename;

    if (!move_uploaded_file($tmp, $target)) {
        throw new RuntimeException('Nie udało się zapisać tła.');
    }

    // Usuwamy stare wersje dopiero po pomyślnym zapisie nowej.
    foreach (['jpg', 'jpeg', 'jfif', 'png', 'webp'] as $extension) {
        $previousFile = __DIR__ . '/fast-backup-background.' . $extension;

        if ($previousFile !== $target && is_file($previousFile)) {
            @unlink($previousFile);
        }
    }

    respond([
        'status' => 'saved',
        'message' => 'Tło zostało zmienione.',
        'url' => '/api/data/' . $filename . '?t=' . bin2hex(random_bytes(8)),
    ]);
}

function readJson(
    string $path,
    mixed $default
): mixed {
    if (!is_file($path)) {
        return $default;
    }

    $content = file_get_contents($path);

    if (
        $content === false ||
        trim($content) === ''
    ) {
        return $default;
    }

    $decoded = json_decode(
        $content,
        true
    );

    return is_array($decoded)
        ? $decoded
        : $default;
}

function writeJsonAtomic(
    string $path,
    mixed $data
): void {
    $dir = dirname($path);

    if (
        !is_dir($dir) &&
        !mkdir($dir, 0775, true) &&
        !is_dir($dir)
    ) {
        throw new RuntimeException(
            'Nie można utworzyć katalogu: '
            . $dir
        );
    }

    $json = json_encode(
        $data,
        JSON_PRETTY_PRINT |
        JSON_UNESCAPED_UNICODE |
        JSON_UNESCAPED_SLASHES
    );

    if ($json === false) {
        throw new RuntimeException(
            'Nie można zakodować JSON.'
        );
    }

    $tmp =
        $path
        . '.tmp-'
        . bin2hex(
            random_bytes(4)
        );

    if (
        file_put_contents(
            $tmp,
            $json,
            LOCK_EX
        ) === false
    ) {
        @unlink($tmp);

        throw new RuntimeException(
            'Nie można zapisać pliku: '
            . $path
        );
    }

    if (!rename($tmp, $path)) {
        @unlink($tmp);

        throw new RuntimeException(
            'Nie można podmienić pliku: '
            . $path
        );
    }
}

function respond(
    array $payload,
    int $status = 200
): never {
    http_response_code($status);

    echo json_encode(
        $payload,
        JSON_PRETTY_PRINT |
        JSON_UNESCAPED_UNICODE |
        JSON_UNESCAPED_SLASHES
    );

    exit;
}