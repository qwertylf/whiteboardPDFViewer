<?php
header('Content-Type: application/json');

ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

set_error_handler(function ($errno, $errstr, $errfile, $errline) {
    throw new ErrorException($errstr, 0, $errno, $errfile, $errline);
});

set_exception_handler(function ($e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'PHP error: ' . $e->getMessage(),
        'where'   => basename($e->getFile()) . ':' . $e->getLine(),
    ]);
    exit;
});

$uploadDir = __DIR__ . '/Uploads/';
$chunksDir = $uploadDir . 'chunks/';

if (!is_dir($uploadDir)) @mkdir($uploadDir, 0755, true);
if (!is_dir($chunksDir)) @mkdir($chunksDir, 0755, true);

// Периодически чистим "зависшие" загрузки (старше 1 часа)
cleanupOldChunks($chunksDir);

$action = $_GET['action'] ?? $_POST['action'] ?? '';

// ═══════════════════════════════════════════════════════
//  ACTION: chunk — принять один кусок
// ═══════════════════════════════════════════════════════
if ($action === 'chunk') {
    $uploadId    = $_POST['uploadId'] ?? '';
    $chunkIndex  = isset($_POST['chunkIndex']) ? (int)$_POST['chunkIndex'] : -1;
    $totalChunks = isset($_POST['totalChunks']) ? (int)$_POST['totalChunks'] : 0;

    if (!preg_match('/^[a-zA-Z0-9_-]{8,64}$/', $uploadId)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Invalid uploadId']);
        exit;
    }
    if ($chunkIndex < 0 || $totalChunks < 1 || $chunkIndex >= $totalChunks) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Invalid chunkIndex/totalChunks']);
        exit;
    }
    if (empty($_FILES['chunk']) || $_FILES['chunk']['error'] !== UPLOAD_ERR_OK) {
        $errCode = $_FILES['chunk']['error'] ?? 'no-file';
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Chunk not received (err=' . $errCode . ')']);
        exit;
    }

    $folder = $chunksDir . $uploadId . '/';
    if (!is_dir($folder)) @mkdir($folder, 0755, true);

    $dest = $folder . $chunkIndex . '.part';
    if (!move_uploaded_file($_FILES['chunk']['tmp_name'], $dest)) {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Failed to save chunk ' . $chunkIndex]);
        exit;
    }

    echo json_encode([
        'success'  => true,
        'received' => $chunkIndex,
        'total'    => $totalChunks,
    ]);
    exit;
}

// ═══════════════════════════════════════════════════════
//  ACTION: finalize — склеить куски и создать комнату
// ═══════════════════════════════════════════════════════
if ($action === 'finalize') {
    @set_time_limit(0);

    $uploadId     = $_POST['uploadId'] ?? '';
    $totalChunks  = isset($_POST['totalChunks']) ? (int)$_POST['totalChunks'] : 0;
    $originalName = $_POST['fileName'] ?? '';
    $originalMime = $_POST['fileType'] ?? '';

    if (!preg_match('/^[a-zA-Z0-9_-]{8,64}$/', $uploadId)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Invalid uploadId']);
        exit;
    }
    if ($totalChunks < 1) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Invalid totalChunks']);
        exit;
    }

    $folder = $chunksDir . $uploadId . '/';
    if (!is_dir($folder)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Upload folder not found — chunks lost']);
        exit;
    }

    // Проверяем, что все куски на месте
    for ($i = 0; $i < $totalChunks; $i++) {
        if (!file_exists($folder . $i . '.part')) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Missing chunk ' . $i]);
            exit;
        }
    }

    // Склеиваем
    $mergedPath = $folder . 'merged.tmp';
    $out = fopen($mergedPath, 'wb');
    if (!$out) {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Cannot open merged file']);
        exit;
    }

    $totalSize = 0;
    for ($i = 0; $i < $totalChunks; $i++) {
        $in = fopen($folder . $i . '.part', 'rb');
        if (!$in) {
            fclose($out);
            @unlink($mergedPath);
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'Cannot open chunk ' . $i]);
            exit;
        }
        while (!feof($in)) {
            $buf = fread($in, 1024 * 1024);
            if ($buf === false) break;
            fwrite($out, $buf);
            $totalSize += strlen($buf);
        }
        fclose($in);
    }
    fclose($out);

    // Определяем MIME с фолбэками (finfo может отсутствовать)
    $detectedMime = '';
    try {
        if (class_exists('finfo')) {
            $finfo = new finfo(FILEINFO_MIME_TYPE);
            $detectedMime = (string) $finfo->file($mergedPath);
        } elseif (function_exists('mime_content_type')) {
            $detectedMime = (string) mime_content_type($mergedPath);
        }
    } catch (Throwable $e) {}

    if ($detectedMime !== '') {
        $detectedMime = trim(explode(';', $detectedMime)[0]);
    }
    if ($detectedMime === '' && $originalMime !== '') {
        $detectedMime = $originalMime;
    }
    if ($detectedMime === '') {
        $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        $extToMime = [
            'pdf'  => 'application/pdf',
            'mp4'  => 'video/mp4',
            'm4v'  => 'video/mp4',
            'webm' => 'video/webm',
            'ogv'  => 'video/ogg',
            'mov'  => 'video/quicktime',
            'mkv'  => 'video/x-matroska',
            'avi'  => 'video/x-msvideo',
        ];
        $detectedMime = $extToMime[$ext] ?? '';
    }

    $allowedMimes = [
        'application/pdf'  => ['ext' => 'pdf',  'type' => 'pdf'],
        'video/mp4'        => ['ext' => 'mp4',  'type' => 'video'],
        'video/webm'       => ['ext' => 'webm', 'type' => 'video'],
        'video/ogg'        => ['ext' => 'ogv',  'type' => 'video'],
        'video/quicktime'  => ['ext' => 'mov',  'type' => 'video'],
        'video/x-matroska' => ['ext' => 'mkv',  'type' => 'video'],
        'video/x-msvideo'  => ['ext' => 'avi',  'type' => 'video'],
    ];

    if (!isset($allowedMimes[$detectedMime])) {
        @unlink($mergedPath);
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'message' => 'Разрешены только PDF и видео. Получено: ' . ($detectedMime ?: 'unknown'),
        ]);
        exit;
    }

    $extension = $allowedMimes[$detectedMime]['ext'];
    $fileType  = $allowedMimes[$detectedMime]['type'];

    // ── Работа с RoomData.json под flock ──
    $roomDataFile = __DIR__ . '/RoomData.json';
    if (!file_exists($roomDataFile)) {
        @file_put_contents($roomDataFile, json_encode(['Rooms' => []], JSON_PRETTY_PRINT));
    }

    $fp = fopen($roomDataFile, 'c+');
    if (!$fp) {
        @unlink($mergedPath);
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Cannot open RoomData.json']);
        exit;
    }
    flock($fp, LOCK_EX);

    $content = '';
    while (!feof($fp)) {
        $content .= fread($fp, 8192);
    }
    $currentData = json_decode($content, true);
    if (!is_array($currentData) || !isset($currentData['Rooms'])) {
        $currentData = ['Rooms' => []];
    }

    cleanupExpiredRooms($currentData, $uploadDir);

    $roomNumber = generateRandomRoomNumber($currentData['Rooms']);
    $finalName  = $roomNumber . '.' . $extension;
    $finalPath  = $uploadDir . $finalName;

    if (file_exists($finalPath)) @unlink($finalPath);

    if (!@rename($mergedPath, $finalPath)) {
        @unlink($mergedPath);
        flock($fp, LOCK_UN);
        fclose($fp);
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Failed to move merged file']);
        exit;
    }

    $newRoom = [
        'Number'      => (string)$roomNumber,
        'PageValue'   => '0',
        'IsPlaying'   => false,
        'LastUpdate'  => round(microtime(true) * 1000),
        'PDFLink'     => './Uploads/' . $finalName,
        'FileType'    => $fileType,
        'Date'        => date('d.m.Y'),
        'ExpiredDate' => date('d.m.Y', strtotime('+2 days')),
    ];

    $roomExists = false;
    foreach ($currentData['Rooms'] as &$room) {
        if (isset($room['Number']) && $room['Number'] === $roomNumber) {
            $room = $newRoom;
            $roomExists = true;
            break;
        }
    }
    unset($room);
    if (!$roomExists) {
        $currentData['Rooms'][] = $newRoom;
    }

    $json = json_encode($currentData, JSON_PRETTY_PRINT);
    ftruncate($fp, 0);
    rewind($fp);
    $ok = fwrite($fp, $json) !== false;
    fflush($fp);
    flock($fp, LOCK_UN);
    fclose($fp);

    if (!$ok) {
        @unlink($finalPath);
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Failed to write RoomData.json']);
        exit;
    }

    // Удаляем папку с кусками
    cleanupChunkFolder($folder);

    echo json_encode([
        'success' => true,
        'message' => 'Файл загружен и комната создана',
        'room'    => $newRoom,
        'size'    => $totalSize,
    ]);
    exit;
}

http_response_code(400);
echo json_encode(['success' => false, 'message' => 'Unknown action: ' . $action]);

// ═══════════════════════════════════════════════════════
//  Helper functions
// ═══════════════════════════════════════════════════════

function cleanupChunkFolder($folder) {
    if (!is_dir($folder)) return;
    $files = glob($folder . '*');
    if (is_array($files)) {
        foreach ($files as $f) {
            if (is_file($f)) @unlink($f);
        }
    }
    @rmdir($folder);
}

function cleanupOldChunks($chunksDir) {
    if (!is_dir($chunksDir)) return;
    $entries = glob($chunksDir . '*', GLOB_ONLYDIR);
    if (!is_array($entries)) return;
    $now = time();
    foreach ($entries as $dir) {
        $mtime = @filemtime($dir);
        if ($mtime !== false && ($now - $mtime) > 3600) {
            foreach (glob($dir . '/*') as $f) @unlink($f);
            @rmdir($dir);
        }
    }
}

function cleanupExpiredRooms(&$roomsData, $uploadDir) {
    $currentTimestamp = time();
    $roomsToKeep = [];
    foreach ($roomsData['Rooms'] as $room) {
        if (!empty($room['ExpiredDate'])) {
            $parts = explode('.', $room['ExpiredDate']);
            if (count($parts) === 3) {
                $expiredTimestamp = mktime(23, 59, 59, (int)$parts[1], (int)$parts[0], (int)$parts[2]);
                if ($expiredTimestamp <= $currentTimestamp) {
                    if (!empty($room['PDFLink'])) {
                        $filename = basename($room['PDFLink']);
                        $path = $uploadDir . $filename;
                        if (file_exists($path)) @unlink($path);
                    }
                    continue;
                }
            }
        }
        $roomsToKeep[] = $room;
    }
    $roomsData['Rooms'] = $roomsToKeep;
}

function generateRandomRoomNumber($existingRooms) {
    for ($i = 0; $i < 100; $i++) {
        $num = (string)rand(1000, 9999);
        $exists = false;
        foreach ($existingRooms as $r) {
            if (isset($r['Number']) && $r['Number'] === $num) {
                $exists = true;
                break;
            }
        }
        if (!$exists) return $num;
    }
    return (string)time();
}