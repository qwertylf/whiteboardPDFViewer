<?php
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    exit(0);
}

$input = json_decode(file_get_contents('php://input'), true);
$roomNumber   = isset($input['roomNumber'])   ? (string)$input['roomNumber']   : '';
$newPageValue = isset($input['newPageValue']) ? (string)$input['newPageValue'] : '';
$isPlaying    = array_key_exists('isPlaying', $input) ? (bool)$input['isPlaying'] : null;

if ($roomNumber === '' || $newPageValue === '' || !is_numeric($newPageValue)) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'message' => 'roomNumber and numeric newPageValue required',
    ]);
    exit;
}

$jsonFile = __DIR__ . '/RoomData.json';

if (!file_exists($jsonFile) || !is_writable($jsonFile)) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'JSON file not writable']);
    exit;
}

try {
    $data = json_decode(file_get_contents($jsonFile), true);
    if ($data === null || !isset($data['Rooms'])) {
        throw new Exception('Invalid JSON format');
    }

    $now = round(microtime(true) * 1000); // ← серверное время
    $roomFound = false;

    foreach ($data['Rooms'] as &$room) {
        if (isset($room['Number']) && $room['Number'] === $roomNumber) {
            $room['PageValue']  = $newPageValue;
            $room['LastUpdate'] = $now;

            // isPlaying передаём только для видео; для PDF не трогаем
            if ($isPlaying !== null) {
                $room['IsPlaying'] = $isPlaying;
            }

            $roomFound = true;
            break;
        }
    }
    unset($room);

    if (!$roomFound) {
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'Room not found']);
        exit;
    }

    if (file_put_contents($jsonFile, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) === false) {
        throw new Exception('Failed to write JSON');
    }

    echo json_encode([
        'success'    => true,
        'message'    => 'Room updated',
        'serverTime' => $now,
        'updatedData' => $data,
    ]);
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Error: ' . $e->getMessage()]);
}