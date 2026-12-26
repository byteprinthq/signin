<?php

return [
    'signin' => [
        'login' => 'Вход через :provider как :name',
        'refused' => 'Вход через :provider отклонён (:why)',
        'create' => 'Создан аккаунт :username через :provider',
        'link' => 'Привязан :provider как :name',
        'link-email' => ':provider привязан как :name после подтверждения почты',
        'unlink' => 'Отвязан :provider (:name)',
        'settings' => 'Изменено место кнопок входа',
        'provider' => [
            'create' => 'Добавлена служба входа :provider',
            'update' => 'Изменена служба входа :provider (:changed)',
            'delete' => 'Удалена служба входа :provider, привязано людей: :people',
        ],
        'release' => ':name в :provider снова разрешён',
        'passkey' => [
            'login' => 'Вход с ключом доступа :name',
            'refused' => 'Вход с ключом доступа :name отклонён',
            'create' => 'Добавлен ключ доступа :name',
            'delete' => 'Удалён ключ доступа :name',
        ],
        'passkeys-on' => 'Включены ключи доступа',
        'passkeys-off' => 'Выключены ключи доступа',
        'found-kept' => 'Службы входа от прежней установки оставлены',
        'found-deleted' => 'Службы входа от прежней установки удалены',
    ],
];
