<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    // Plata online cu cardul. Cheile se pot pune aici (din .env) sau din admin, la Setări clinică → Plăți online.
    'stripe' => [
        'secret' => env('STRIPE_SECRET'),
        'webhook_secret' => env('STRIPE_WEBHOOK_SECRET'),
    ],

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    // Panoul VITIM AI (ai.vitim.ro): semnal orar si remedieri SEO din lista fixa. Fara cod, conectorul nu face nimic.
    // Codul (contine secretul site-ului) se pune doar in .env pe server, niciodata in depozit. Vezi docs/INTEGRARE-VITIM-AI.md.
    'vitim' => [
        'code' => env('VITIM_CONNECTION_CODE'),
        'remote_fixes' => env('VITIM_REMOTE_FIXES', true),
        // Pagini publice cu date personale (cos, finalizare, confirmarea comenzii, contul clientului): HTML-ul nu se atinge.
        'except' => ['cos', 'cos/*', 'finalizare', 'finalizare/*', 'comanda/*', 'contul-meu', 'contul-meu/*', 'newsletter/*'],
    ],

];
