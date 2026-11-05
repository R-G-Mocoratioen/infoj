<?php
header('Content-Type: application/json');

function calculateDistance($old_latitude, $old_longitude, $latitude, $longitude)
{
    // 地球平均半径（单位：米）
    $earthRadius = 6371000;

    // 将度转换为弧度
    $lat1 = deg2rad($old_latitude);
    $lon1 = deg2rad($old_longitude);
    $lat2 = deg2rad($latitude);
    $lon2 = deg2rad($longitude);

    // 计算纬度和经度的差值
    $deltaLat = $lat2 - $lat1;
    $deltaLon = $lon2 - $lon1;

    // Haversine 公式
    $a = sin($deltaLat / 2) * sin($deltaLat / 2) +
        cos($lat1) * cos($lat2) * sin($deltaLon / 2) * sin($deltaLon / 2);
    $c = 2 * atan2(sqrt($a), sqrt(1 - $a));

    // 计算距离
    $distance = $earthRadius * $c;

    return $distance; // 返回距离，单位：米
}

// 获取 POST 数据
$data = json_decode(file_get_contents('php://input'), true);
// 检查必要的数据是否缺失
if (
    !isset($data['userId']) || empty($data['userId']) ||
    !isset($data['latitude']) || !isset($data['longitude']) || !isset($data['accuracy'])
) {
    echo json_encode(['success' => false, 'error' => '缺少必要的参数']);
    exit;
}

$userId = $data['userId'];
$latitude = $data['latitude'];
$longitude = $data['longitude'];
$accuracy = $data['accuracy'];

if ((string)$userId != (string)($myUser['username'])) {
    //$myname = strlen($myUser['username']);
    //$myid = strlen($userId);
    echo json_encode(['success' => false, 'error' => "用户ID不匹配"]);
    exit;
}

// 插入或更新位置数据
// $sql = "INSERT INTO user_runner (user_id, latitude, longitude, accuracy) VALUES ('{$userId}', '{$latitude}', '{$longitude}', '{$accuracy}' ON DUPLICATE KEY UPDATE latitude = '{$latitude}',longitude = '{$longitude}',accuracy = '{$accuracy}'";
if (DB::selectCount("SELECT COUNT(*) FROM user_runner WHERE username = '{$userId}'") > 0) {
    $userdata = DB::selectFirst("SELECT * FROM user_runner WHERE username = '{$userId}'");
    $old_latitude = $userdata['latitude'];
    $old_longitude = $userdata['longitude'];
    // 计算 (old_latitude, old_longitude) 和 (latitude, longitude) 之间的距离 (米)
    $old_meter = $userdata['total_meter'];
    $distance = calculateDistance($old_latitude, $old_longitude, $latitude, $longitude);
    if ($distance > 10) {
        $total_meter = $old_meter + $distance;
        DB::update("UPDATE user_runner SET latitude = {$latitude}, longitude = {$longitude}, total_meter = {$total_meter} WHERE username = '{$userId}'");
    }
} else DB::update("insert into user_runner (username, latitude, longitude) values ('{$userId}', {$latitude}, {$longitude})");

echo json_encode(['success' => true]);
