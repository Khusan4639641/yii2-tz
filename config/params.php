<?php

if (getenv('DEMO_PAY_SECRET') === false && is_file(dirname(__DIR__) . '/.env')) {
    $environment = parse_ini_file(dirname(__DIR__) . '/.env', false, INI_SCANNER_RAW);
    if (isset($environment['DEMO_PAY_SECRET'])) {
        putenv('DEMO_PAY_SECRET=' . $environment['DEMO_PAY_SECRET']);
    }
}

return [
    'demoPaySecret' => getenv('DEMO_PAY_SECRET') ?: null,
    'adminEmail' => 'admin@example.com',
    'senderEmail' => 'noreply@example.com',
    'senderName' => 'Example.com mailer',
];
