<?php
// Keep account salts and credentials; change only the deployment addresses.
$settings = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
$path = '/site/web/app/.config.php';
$config = include $path;
if (!is_array($config) || !isset($config['database'])) {
    throw new RuntimeException('Missing restored private website configuration');
}
$host = $settings['host'];
$port = (int)$settings['port'];
$protocol = $settings['protocol'];
if ($host === '' || !in_array($protocol, ['http', 'https'], true) || $port < 1 || $port > 65535) {
    throw new RuntimeException('Invalid public address in .env');
}
$config['web']['domain'] = null;
foreach (['main', 'blog'] as $name) {
    $config['web'][$name] = ['protocol'=>$protocol, 'host'=>$host, 'port'=>$port];
}
$config['database']['host'] = '127.0.0.1';
$config['database']['password'] = $settings['database_password'];
$text = "<?php\nreturn " . var_export($config, true) . ";\n";
file_put_contents($path, $text);
chown($path, 0); chgrp($path, 33); chmod($path, 0640);
$judgePath = '/judge/.conf.json';
$judge = json_decode(file_get_contents($judgePath), true, 512, JSON_THROW_ON_ERROR);
$judge['uoj_protocol'] = 'http';
$judge['uoj_host'] = '127.0.0.1';
$judge['uoj_http_host'] = $host . (in_array($port, [80, 443], true) ? '' : ':' . $port);
file_put_contents($judgePath, json_encode($judge, JSON_THROW_ON_ERROR));
chown($judgePath, 0); chmod($judgePath, 0600);
file_put_contents('/judge/.database.json', json_encode($config['database'], JSON_THROW_ON_ERROR));
chown('/judge/.database.json', 0); chmod('/judge/.database.json', 0600);
echo "Public address and private internal database settings configured\n";
