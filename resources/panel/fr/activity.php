<?php

return [
    'signin' => [
        'login' => 'Connexion avec :provider en tant que :name',
        'refused' => 'Connexion avec :provider refusée (:why)',
        'create' => 'Compte :username créé avec :provider',
        'link' => ':provider lié en tant que :name',
        'link-email' => ':provider lié en tant que :name après confirmation de l’adresse e-mail',
        'unlink' => ':provider délié (:name)',
        'settings' => 'Emplacement des boutons de connexion modifié',
        'provider' => [
            'create' => 'Fournisseur de connexion :provider ajouté',
            'update' => 'Fournisseur de connexion :provider modifié (:changed)',
            'delete' => 'Fournisseur de connexion :provider supprimé, personnes liées : :people',
        ],
        'release' => ':name de nouveau autorisé chez :provider',
        'passkey' => [
            'login' => 'Connexion avec la clé d’accès :name',
            'refused' => 'Connexion avec la clé d’accès :name refusée',
            'create' => 'Clé d’accès :name ajoutée',
            'delete' => 'Clé d’accès :name retirée',
        ],
        'passkeys-on' => 'Clés d’accès activées',
        'passkeys-off' => 'Clés d’accès désactivées',
        'found-kept' => 'Fournisseurs de connexion d’une installation précédente conservés',
        'found-deleted' => 'Fournisseurs de connexion d’une installation précédente supprimés',
    ],
];
