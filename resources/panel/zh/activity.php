<?php

return [
    'signin' => [
        'login' => '通过 :provider 以 :name 登录',
        'refused' => ':provider 登录被拒绝（:why）',
        'create' => '通过 :provider 创建了账号 :username',
        'link' => '关联了 :provider（:name）',
        'link-email' => '确认邮箱后关联了 :provider（:name）',
        'unlink' => '取消关联 :provider（:name）',
        'settings' => '更改了登录按钮的位置',
        'provider' => [
            'create' => '添加了登录提供方 :provider',
            'update' => '修改了登录提供方 :provider（:changed）',
            'delete' => '删除了登录提供方 :provider，已关联人数：:people',
        ],
        'release' => '重新允许了 :provider 的 :name',
        'passkey' => [
            'login' => '使用通行密钥 :name 登录',
            'refused' => '通行密钥 :name 登录被拒绝',
            'create' => '添加了通行密钥 :name',
            'delete' => '移除了通行密钥 :name',
        ],
        'passkeys-on' => '开启了通行密钥',
        'passkeys-off' => '关闭了通行密钥',
        'found-kept' => '保留了之前安装的登录提供方',
        'found-deleted' => '删除了之前安装的登录提供方',
    ],
];
