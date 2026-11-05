<?php
if ($myUser == null) {
    redirectToLogin();
}
?>
<?php echoUOJPageHeader('InfOJ Runner') ?>
<h2>InfOJ Runner Project</h2>
<div class="panel panel-info">
    <div class="panel-heading">
        <h3 class="panel-title">当前跑步里程 / Current running mileage:
            <?php
            foreach (DB::selectAll("select * from user_runner where username = '{$myUser['username']}'") as $reg) {
                echo $reg['total_meter'];
            }
            ?>
            m
        </h3>
        <h3 class="panel-title">需要的跑步里程 / Required running mileage: 3000m
        </h3>
        若要刷新里程，请等待至少十秒后刷新本页面。（注：不刷新的话，服务器上的里程也会自动更新，只是暂时不会显示而已，请不要过于频繁地刷新。）

        Note: To refresh the mileage, please manually refresh this page, but please wait at least ten seconds before refreshing. (Note: If you don't refresh, the mileage on the server will still update automatically; it just won't be displayed immediately. So do not refresh too frequently.)
    </div>
    <div class="panel-body">
        <div id="geoResult" class="mt-3">
            <div class="alert alert-info">正在定位...</div>
        </div>
    </div>
</div>

<script>
    const userId = <?php echo json_encode($myUser['username']); ?>;
    document.addEventListener('DOMContentLoaded', function() {
        const resultDiv = document.getElementById('geoResult');

        if (!navigator.geolocation) {
            resultDiv.innerHTML = '<div class="alert alert-danger">该浏览器不支持地理位置功能</div>';
            return;
        }

        function updateStatus(message, alertClass = 'info') {
            resultDiv.innerHTML = `<div class="alert alert-${alertClass}">${message}</div>`;
        }

        function saveLocationToServer(latitude, longitude, accuracy) {
            fetch('/save-location', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                    },
                    body: JSON.stringify({
                        userId: userId,
                        latitude: latitude,
                        longitude: longitude,
                        accuracy: accuracy
                    })
                })
                .then(response => response.json())
                .then(data => {
                    if (data.success) {
                        console.log('位置保存成功');
                    } else {
                        console.error('位置保存失败:', data.error);
                    }
                })
                .catch(error => console.error('错误:', error));
        }

        function requestLocation() {
            updateStatus('正在请求地理位置权限...');

            navigator.geolocation.getCurrentPosition(
                function(position) {
                    let content = `
                        <div class="alert alert-success">
                            <p>纬度：${position.coords.latitude}</p>
                            <p>经度：${position.coords.longitude}</p>
                            <p>精度：±${position.coords.accuracy}米</p>
                        </div>
                    `;
                    if (position.coords.accuracy > 100) {
                        content = '<div class="alert alert-warning">位置精度较低 (> 100m)，请更换设备或刷新本页面</div>';
                    } else {
                        saveLocationToServer(position.coords.latitude, position.coords.longitude, position.coords.accuracy);
                    }
                    resultDiv.innerHTML = content;
                },
                function(error) {
                    switch (error.code) {
                        case error.PERMISSION_DENIED:
                            updateStatus('用户拒绝了地理位置请求', 'danger');
                            break;
                        case error.POSITION_UNAVAILABLE:
                            updateStatus('位置信息不可用', 'danger');
                            break;
                        case error.TIMEOUT:
                            updateStatus('请求超时，正在重试...', 'warning');
                            break;
                        default:
                            updateStatus('发生未知错误', 'danger');
                    }
                }, {
                    enableHighAccuracy: true,
                    timeout: 5000, // 5秒超时设置
                    maximumAge: 0
                }
            );
        }

        requestLocation();

        setInterval(requestLocation, 5000);
    });
</script>

<?php echoUOJPageFooter() ?>