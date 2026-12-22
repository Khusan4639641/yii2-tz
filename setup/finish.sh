#!/usr/bin/env bash
set -euo pipefail
cd /var/www/project24
if [ "$(id -u)" -ne 0 ]; then
    echo 'Run with sudo bash /var/www/project24/setup/finish.sh' >&2
    exit 1
fi
if [ -e /etc/nginx/sites-available/project24.local ] || [ -L /etc/nginx/sites-available/project24.local ] || [ -e /etc/nginx/sites-enabled/project24.local ] || [ -L /etc/nginx/sites-enabled/project24.local ]; then
    echo 'Nginx configuration already exists; stopped.' >&2
    exit 1
fi
if grep -RqE 'server_name[^;]*\bproject24\.local\b' /etc/nginx; then
    echo 'Domain already configured in Nginx; stopped.' >&2
    exit 1
fi
if getent hosts project24.local >/dev/null; then
    echo 'Domain already resolves; stopped.' >&2
    exit 1
fi
php <<'PHP'
<?php
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$admin = new mysqli('localhost', 'root', '');
if ($admin->query("SELECT SCHEMA_NAME FROM INFORMATION_SCHEMA.SCHEMATA WHERE SCHEMA_NAME = 'project24'")->num_rows > 0
    || $admin->query("SELECT User FROM mysql.user WHERE User = 'project24'")->num_rows > 0) {
    throw new RuntimeException('Database or user project24 already exists; stopped.');
}
$password = bin2hex(random_bytes(24));
$admin->query('CREATE DATABASE `project24` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$admin->query("CREATE USER 'project24'@'localhost' IDENTIFIED BY '$password'");
$admin->query("GRANT ALL PRIVILEGES ON `project24`.* TO 'project24'@'localhost'");
$config = [
    'class' => 'yii\\db\\Connection',
    'dsn' => 'mysql:host=localhost;dbname=project24',
    'username' => 'project24',
    'password' => $password,
    'charset' => 'utf8mb4',
];
file_put_contents('config/db.php', "<?php\n\nreturn " . var_export($config, true) . ";\n");
chown('config/db.php', 'tempadmin');
chgrp('config/db.php', 'www-data');
chmod('config/db.php', 0640);
echo "Database project24 created. MySQL server: ", $admin->server_info, "\n";
PHP
install -m 0644 setup/project24.local.conf /etc/nginx/sites-available/project24.local
ln -s /etc/nginx/sites-available/project24.local /etc/nginx/sites-enabled/project24.local
nginx -t
printf '\n127.0.0.1 project24.local\n' >> /etc/hosts
systemctl reload nginx
php <<'PHP'
<?php
require 'vendor/autoload.php';
require 'vendor/yiisoft/yii2/Yii.php';
$db = Yii::createObject(require 'config/db.php');
echo 'MySQL connection: ', $db->createCommand('SELECT DATABASE()')->queryScalar(), "\n";
PHP
curl --noproxy '*' --fail --silent --show-error -o /dev/null -w 'Site HTTP status: %{http_code}\n' http://project24.local/
