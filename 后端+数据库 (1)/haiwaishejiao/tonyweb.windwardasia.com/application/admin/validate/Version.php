<?php

namespace app\admin\validate;

use think\Validate;

class Version extends Validate
{
    protected $rule = [
        'app_id' => 'require|max:64',
        'package_name' => 'require|max:128',
        'platform' => 'require|in:android,ios',
        'channel' => 'require|max:32',
        'version_name' => 'require|max:32',
        'version_code' => 'require|integer|gt:0',
        'min_supported_version_code' => 'require|integer|egt:0',
        'update_mode' => 'require|in:optional,force',
        'download_strategy' => 'require|in:store,browser',
        'status' => 'require|in:draft,published,disabled',
    ];

    protected $message = [
        'app_id.require' => 'AppID不能为空',
        'package_name.require' => '包名或Bundle ID不能为空',
        'version_name.require' => '版本名称不能为空',
        'version_code.gt' => '版本代码必须大于0',
    ];

    protected $scene = [
        'add' => [
            'app_id', 'package_name', 'platform', 'channel', 'version_name', 'version_code',
            'min_supported_version_code', 'update_mode', 'download_strategy', 'status',
        ],
        'edit' => [
            'app_id', 'package_name', 'platform', 'channel', 'version_name', 'version_code',
            'min_supported_version_code', 'update_mode', 'download_strategy', 'status',
        ],
    ];
}
