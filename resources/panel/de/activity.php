<?php

return [
    'signin' => [
        'login' => 'Mit :provider als :name angemeldet',
        'refused' => 'Anmeldung mit :provider abgelehnt (:why)',
        'create' => 'Konto :username mit :provider angelegt',
        'link' => ':provider als :name verknüpft',
        'link-email' => ':provider als :name nach Bestätigung der E-Mail-Adresse verknüpft',
        'unlink' => ':provider getrennt (:name)',
        'settings' => 'Platz der Anmeldeknöpfe geändert',
        'provider' => [
            'create' => 'Anmeldeanbieter :provider hinzugefügt',
            'update' => 'Anmeldeanbieter :provider geändert (:changed)',
            'delete' => 'Anmeldeanbieter :provider gelöscht, verknüpfte Personen: :people',
        ],
        'release' => ':name bei :provider wieder zugelassen',
        'passkey' => [
            'login' => 'Mit dem Passkey :name angemeldet',
            'refused' => 'Anmeldung mit dem Passkey :name abgelehnt',
            'create' => 'Passkey :name hinzugefügt',
            'delete' => 'Passkey :name entfernt',
        ],
        'passkeys-on' => 'Passkeys eingeschaltet',
        'passkeys-off' => 'Passkeys ausgeschaltet',
        'found-kept' => 'Anmeldeanbieter einer früheren Installation behalten',
        'found-deleted' => 'Anmeldeanbieter einer früheren Installation gelöscht',
    ],
];
