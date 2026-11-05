<?php
    requirePHPLib('form');

    // 1. 权限校验：必须登录
    if ($myUser == null) {
        redirectToLogin();
    }

    $username_escaped = DB::escape($myUser['username']);

    // 2. 初始状态检查：检查用户是否已经签到过
    $already_record = DB::selectFirst("select * from user_cfrc_26 where username = '$username_escaped'");
    $has_checked_in = ($already_record != null);

    // 3. 后端处理签到请求
    if (isset($_POST['action']) && $_POST['action'] == 'do_checkin') {
        // 安全检查：如果已经签到过，直接拦截 POST 请求
        if ($has_checked_in) {
            die(json_encode(['status' => 'error', 'msg' => '您已经签到过了，请勿重复操作！']));
        }

        $user_lat = (float)$_POST['lat'];
        $user_lng = (float)$_POST['lng'];

        // 目标坐标
        $target_lat = 40.17614472172255;
        $target_lng = 116.15815622046614;

        // Haversine 公式计算距离 (km)
        $earth_radius = 6371;
        $dLat = deg2rad($user_lat - $target_lat);
        $dLon = deg2rad($user_lng - $target_lng);
        $a = sin($dLat/2) * sin($dLat/2) + cos(deg2rad($target_lat)) * cos(deg2rad($user_lat)) * sin($dLon/2) * sin($dLon/2);
        $c = 2 * atan2(sqrt($a), sqrt(1-$a));
        $distance = $earth_radius * $c;

        if ($distance <= 2.0) {
            // 写入数据库
            DB::query("insert into user_cfrc_26 (username, checkedin) values ('$username_escaped', 1)");
            die(json_encode(['status' => 'success', 'msg' => '签到成功！']));
        } else {
            die(json_encode(['status' => 'error', 'msg' => '位置不合法，签到失败']));
        }
    }

    // 4. 页面头部
    echoUOJPageHeader('现场签到 / Check in');
?>

<div class="container">
    <div class="row">
        <div class="col-sm-12">
            <h2>签到系统 / Check-in System</h2>
            <div class="panel panel-default">
                <div class="panel-body text-center">
                    <p class="lead">InfOJ Conference 2026 签到</p>
                    <hr/>
                    
                    <div id="checkin-area">
                        <?php if ($has_checked_in): ?>
                            <div class="alert alert-success">
                                <h4><span class="glyphicon glyphicon-ok"></span> 您已签到</h4>
                            </div>
                            <button class="btn btn-default btn-lg" disabled>已签到 / Checked in</button>
                        <?php else: ?>
                            <button type="button" id="btn-checkin" class="btn btn-primary btn-lg">
                                <span class="glyphicon glyphicon-map-marker"></span> 立即签到 / Check in
                            </button>
                        <?php endif; ?>
                    </div>

                    <div id="geo-info" style="margin-top: 20px;"></div>
                </div>
            </div>
        </div>
    </div>
</div>

<script type="text/javascript">
    $(document).ready(function() {
        $('#btn-checkin').click(function() {
            const btn = $(this);
            const infoDiv = $('#geo-info');
            
            if (!navigator.geolocation) {
                alert("浏览器不支持地理位置功能。");
                return;
            }

            btn.prop('disabled', true).text('正在定位...');
            infoDiv.html('<div class="alert alert-info">正在获取精确坐标...</div>');

            navigator.geolocation.getCurrentPosition(
                function(position) {
                    $.post(window.location.href, {
                        action: 'do_checkin',
                        lat: position.coords.latitude,
                        lng: position.coords.longitude
                    }, function(data) {
                        try {
                            const res = JSON.parse(data);
                            alert(res.msg);
                            if (res.status === 'success') {
                                location.reload(); // 成功后刷新，更新界面状态
                            } else {
                                btn.prop('disabled', false).html('<span class="glyphicon glyphicon-map-marker"></span> 立即签到 / Check in');
                            }
                        } catch(e) {
                            alert("服务器返回异常");
                        }
                    }).fail(function() {
                        alert("网络错误，请重试。");
                        btn.prop('disabled', false).text('立即签到 / Check in');
                    });
                },
                function(error) {
                    btn.prop('disabled', false).text('立即签到 / Check in');
                    alert("定位失败：" + error.message);
                },
                { enableHighAccuracy: true, timeout: 10000 }
            );
        });
    });
</script>

<?php echoUOJPageFooter() ?>
