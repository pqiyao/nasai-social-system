<?php

return [
    'autoload' => false,
    'hooks' => [
        'app_init' => [
            'alioss',
            'epay',
        ],
        'module_init' => [
        ],
        'upload_config_init' => [
            'alioss',
        ],
        'upload_delete' => [
            'alioss',
        ],
        'config_init' => [
            'summernote',
        ],
        'user_sidenav_after' => [
            'withdraw',
        ],
    ],
    'route' => [],
    'priority' => [],
    'domain' => '',
];
