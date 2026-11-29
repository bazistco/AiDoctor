<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],
    'novu' => [
        'api_key' => env('NOVU_SECRET_KEY','9bf460e9cafb98ca32e7da42e36a5217'),
    ],
    'bale' => [
        'token' => env('BALE_BOT_TOKEN','1911556491:Ao6A093NY9dt77REf9yfVj13pktDlfm_vFc'),
        'channel_id' => env('BALE_CHANNEL_ID','5881063826'),
        'enabled' => env('BALE_LOG_ENABLED', true),
    ],


];
