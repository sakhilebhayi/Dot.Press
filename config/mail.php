<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Mailer
    |--------------------------------------------------------------------------
    |
    | This option controls the default mailer that is used to send all email
    | messages unless another mailer is explicitly specified when sending
    | the message. All additional mailers can be configured within the
    | "mailers" array. Examples of each type of mailer are provided.
    |
    */

    'default' => env('MAIL_MAILER', 'log'),

    /*
    |--------------------------------------------------------------------------
    | Mailer Configurations
    |--------------------------------------------------------------------------
    |
    | Here you may configure all of the mailers used by your application plus
    | their respective settings. Several examples have been configured for
    | you and you are free to add your own as your application requires.
    |
    | Laravel supports a variety of mail "transport" drivers that can be used
    | when delivering an email. You may specify which one you're using for
    | your mailers below. You may also add additional mailers if needed.
    |
    | Supported: "smtp", "sendmail", "mailgun", "ses", "ses-v2",
    |            "postmark", "resend", "log", "array",
    |            "failover", "roundrobin"
    |
    */

    'mailers' => [

        'smtp' => [
            'transport' => 'smtp',
            'scheme' => env('MAIL_SCHEME'),
            'url' => env('MAIL_URL'),
            // EA-8 R3-06: no silent 127.0.0.1 fallback. A host with no MAIL_HOST (or MAIL_URL) has no mail server, and
            // press:mail-check says so instead of reporting the framework's placeholder as deliverable.
            'host' => env('MAIL_HOST', ''),
            'port' => env('MAIL_PORT', 2525),
            'username' => env('MAIL_USERNAME'),
            'password' => env('MAIL_PASSWORD'),
            'timeout' => null,
            'local_domain' => env('MAIL_EHLO_DOMAIN', parse_url((string) env('APP_URL', 'http://localhost'), PHP_URL_HOST)),
        ],

        'ses' => [
            'transport' => 'ses',
        ],

        'postmark' => [
            'transport' => 'postmark',
            // 'message_stream_id' => env('POSTMARK_MESSAGE_STREAM_ID'),
            // 'client' => [
            //     'timeout' => 5,
            // ],
        ],

        'resend' => [
            'transport' => 'resend',
        ],

        'sendmail' => [
            'transport' => 'sendmail',
            'path' => env('MAIL_SENDMAIL_PATH', '/usr/sbin/sendmail -bs -i'),
        ],

        'log' => [
            'transport' => 'log',
            'channel' => env('MAIL_LOG_CHANNEL'),
        ],

        'array' => [
            'transport' => 'array',
        ],

        'failover' => [
            'transport' => 'failover',
            'mailers' => [
                'smtp',
                'log',
            ],
            'retry_after' => 60,
        ],

        'roundrobin' => [
            'transport' => 'roundrobin',
            'mailers' => [
                'ses',
                'postmark',
            ],
            'retry_after' => 60,
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Global "From" Address
    |--------------------------------------------------------------------------
    |
    | You may wish for all emails sent by your application to be sent from
    | the same address. Here you may specify a name and address that is
    | used globally for all emails that are sent by your application.
    |
    */

    // EA-4 E-01: the fleet sender, as on the other Dot platforms. Never example.com, never "Laravel": a name left at the
    // framework default (or copied from an unfinished APP_NAME) falls back to Dot.Press. `php artisan press:mail-check`
    // reports what is in effect and fails in production on a log/array mailer or an example.com sender.
    // EA-8 R3-06: press:mail-check fails on a sender outside these domains (comma-separated). The fleet sends from
    // infodot.co.za; set MAIL_ALLOWED_SENDER_DOMAINS to allow a custom domain whose SPF/DKIM is in place.
    'allowed_sender_domains' => array_values(array_filter(array_map(
        fn (string $domain): string => mb_strtolower(trim($domain)),
        explode(',', (string) (env('MAIL_ALLOWED_SENDER_DOMAINS') ?: 'infodot.co.za')),
    ))),

    'from' => [
        'address' => env('MAIL_FROM_ADDRESS') ?: 'no-reply@infodot.co.za',
        'name' => in_array(trim((string) env('MAIL_FROM_NAME')), ['', 'Laravel', '${APP_NAME}'], true) ? 'Dot.Press' : env('MAIL_FROM_NAME'),
    ],

    // EA-4 E-07: the name printed in the mail header, footer and sign-off. Fixed, so it never depends on APP_NAME.
    'brand' => 'Dot.Press',

];
