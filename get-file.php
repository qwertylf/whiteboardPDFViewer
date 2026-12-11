<?php
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');

$roomDataFile = __DIR__ . '/RoomData.json';
$uploadDir    = __DIR__ . '/Uploads/';

function loadRoomData($file) {
    try {
        $jsonData = file_get_contents($file);
        if ($jsonData === false) {
            throw new Exception('Failed to load room data');
        }
        $roomData = json_decode($jsonData, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new Exception('Invalid JSON format');
        }
        return $roomData;
    } catch (Exception $error) {
        error_log('Error loading room data: ' . $error->getMessage());
        return null;
    }
}

function cleanupExpiredRooms(&$roomsData, $uploadDir) {
    $now  = time();
    $keep = [];
    foreach ($roomsData['Rooms'] as $room) {
        if (!empty($room['ExpiredDate'])) {
            $parts = explode('.', $room['ExpiredDate']);
            if (count($parts) === 3) {
                // формат d.m.Y → день, месяц, год
                $exp = mktime(23, 59, 59, (int)$parts[1], (int)$parts[0], (int)$parts[2]);
                if ($exp <= $now) {
                    if (!empty($room['PDFLink'])) {
                        $path = $uploadDir . basename($room['PDFLink']);
                        if (file_exists($path)) @unlink($path);
                    }
                    continue;
                }
            }
        }
        $keep[] = $room;
    }
    $roomsData['Rooms'] = $keep;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $roomData = loadRoomData($roomDataFile);

    if ($roomData) {
        $before = count($roomData['Rooms']);
        cleanupExpiredRooms($roomData, $uploadDir);
        $after = count($roomData['Rooms']);

        // Если что-то удалили — сохраняем обратно под flock
        if ($after !== $before) {
            $fp = fopen($roomDataFile, 'c+');
            if ($fp) {
                flock($fp, LOCK_EX);
                ftruncate($fp, 0);
                rewind($fp);
                fwrite($fp, json_encode($roomData, JSON_PRETTY_PRINT));
                fflush($fp);
                flock($fp, LOCK_UN);
                fclose($fp);
            }
        }

        echo json_encode([
            'success'    => true,
            'data'       => $roomData,
            'serverTime' => round(microtime(true) * 1000),
        ]);
    } else {
        echo json_encode([
            'success' => false,
            'error'   => 'Failed to load room data',
        ]);
    }
}
?>