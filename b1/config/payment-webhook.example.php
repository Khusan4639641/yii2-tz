<?php

return [
    'params' => require __DIR__ . '/params.example.php',
    'components' => [
        'urlManager' => [
            'enablePrettyUrl' => true,
            'showScriptName' => false,
            'rules' => [
                'payment/webhook' => 'payment/webhook',
            ],
        ],
    ],
];
