<?php

return [
    'signin' => [
        'login' => 'Entró con :provider como :name',
        'refused' => 'Acceso con :provider rechazado (:why)',
        'create' => 'Creó la cuenta :username con :provider',
        'link' => 'Vinculó :provider como :name',
        'link-email' => 'Se vinculó :provider como :name tras confirmar el correo',
        'unlink' => 'Desvinculó :provider (:name)',
        'settings' => 'Cambió el lugar de los botones de acceso',
        'provider' => [
            'create' => 'Añadió el proveedor de acceso :provider',
            'update' => 'Cambió el proveedor de acceso :provider (:changed)',
            'delete' => 'Eliminó el proveedor de acceso :provider, personas vinculadas: :people',
        ],
        'release' => 'Permitió de nuevo a :name en :provider',
        'passkey' => [
            'login' => 'Entró con la llave de acceso :name',
            'refused' => 'Acceso con la llave de acceso :name rechazado',
            'create' => 'Añadió la llave de acceso :name',
            'delete' => 'Quitó la llave de acceso :name',
        ],
        'passkeys-on' => 'Activó las llaves de acceso',
        'passkeys-off' => 'Desactivó las llaves de acceso',
        'found-kept' => 'Conservó los proveedores de acceso de una instalación anterior',
        'found-deleted' => 'Eliminó los proveedores de acceso de una instalación anterior',
    ],
];
