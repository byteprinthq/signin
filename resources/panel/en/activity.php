<?php

return [
    'signin' => [
        'login' => 'Signed in with :provider as :name',
        'refused' => 'Sign-in with :provider was refused (:why)',
        'create' => 'Made the account :username with :provider',
        'link' => 'Linked :provider as :name',
        'link-email' => 'Linked :provider as :name after confirming the e-mail address',
        'unlink' => 'Unlinked :provider (:name)',
        'settings' => 'Changed the place of the sign-in buttons',
        'provider' => [
            'create' => 'Added the sign-in provider :provider',
            'update' => 'Changed the sign-in provider :provider (:changed)',
            'delete' => 'Deleted the sign-in provider :provider, people linked: :people',
        ],
        'release' => 'Allowed :name at :provider again',
        'passkey' => [
            'login' => 'Signed in with the passkey :name',
            'refused' => 'Sign-in with the passkey :name was refused',
            'create' => 'Added the passkey :name',
            'delete' => 'Removed the passkey :name',
        ],
        'passkeys-on' => 'Switched on passkeys',
        'passkeys-off' => 'Switched off passkeys',
        'found-kept' => 'Kept the sign-in providers of an earlier install',
        'found-deleted' => 'Deleted the sign-in providers of an earlier install',
    ],
];
