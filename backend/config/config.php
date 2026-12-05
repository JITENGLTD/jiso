<?php
declare(strict_types=1);

/**
 * Shipped configuration defaults.
 *
 * NEVER put real secrets in this file - it is version controlled.
 * Put them in the .env file in the application root (outside the web root).
 */
return [
    // --- Application ---------------------------------------------------
    'APP_NAME'          => 'JiSo',
    'APP_URL'           => 'https://example.com',
    'APP_ENV'           => 'production',   // local | staging | production
    'APP_KEY'           => 'CHANGE-ME-32-CHAR-RANDOM-STRING', // openssl_random_pseudo_bytes
    'APP_DEBUG'         => false,
    'APP_TIMEZONE'      => 'UTC',
    'APP_SUPPORT_EMAIL' => 'support@example.com',

    // --- Paths (filled in by bootstrap) --------------------------------
    'APP_ROOT'          => '',
    'PUBLIC_PATH'       => '',
    'SRC_PATH'          => '',
    'CONFIG_PATH'       => '',
    'STORAGE_PATH'      => '',

    // --- Database ------------------------------------------------------
    'DB_DRIVER'         => 'mysql',   // mysql | sqlite
    'DB_HOST'           => '127.0.0.1',
    'DB_PORT'           => 3306,
    'DB_NAME'           => '',
    'DB_USER'           => '',
    'DB_PASS'           => '',
    'DB_PATH'           => '',        // sqlite file (local development)

    // --- Sessions / cookies -------------------------------------------
    'SESSION_SECURE_COOKIE' => true,   // set to false only for local http testing
    'AUTH_COOKIE'       => 'access_token',
    'TRUST_PROXY'       => false,      // enable behind Cloudflare / a load balancer
    'FORCE_HTTPS'       => true,       // redirect plain HTTP to HTTPS

    // --- Mail ----------------------------------------------------------
    'MAIL_TRANSPORT'    => 'mail',     // mail | log | none
    'MAIL_FROM_ADDRESS' => '',
    'MAIL_FROM_NAME'    => '',

    // --- WebRTC / TURN --------------------------------------------------
    'STUN_URLS'         => 'stun:stun.l.google.com:19302,stun:stun1.l.google.com:19302',
    'TURN_URLS'         => '',
    'TURN_STATIC_USER'  => '',
    'TURN_STATIC_CRED'  => '',
    'TURN_PROVIDER'     => 'static',   // static | metered | twilio | cloudflare
    'TURN_API_URL'      => '',
    'TURN_API_KEY'      => '',
    'TURN_API_SECRET'   => '',
    'TURN_CREDENTIAL_TTL' => 3600,

    // --- Realtime transport --------------------------------------------
    'REALTIME_DRIVER'   => 'polling',  // polling | ably | firebase
    'REALTIME_POLL_MS'  => 2000,       // active polling interval (milliseconds)
    'REALTIME_POLL_IDLE_MS' => 6000,   // slower when the tab is hidden / idle
    'REALTIME_PUSH_URL' => '',
    'REALTIME_PUSH_KEY' => '',

    // --- Media storage --------------------------------------------------
    'STORAGE_DRIVER'    => 'local',    // local | s3 | r2
    'STORAGE_BUCKET'    => '',
    'STORAGE_REGION'    => '',
    'STORAGE_ENDPOINT'  => '',
    'STORAGE_KEY'       => '',
    'STORAGE_SECRET'    => '',
    'STORAGE_CDN_BASE'  => '',

    // --- Payments -------------------------------------------------------
    // The money is Nigerian Naira. The keys of the gateways and the account
    // the members pay into live in the .env file of the installation.
    'PAYMENT_PROVIDER'  => 'mock',     // mock | paystack | stripe | bank
    'PAYMENT_SECRET'    => '',
    'PAYMENT_PUBLIC_KEY'=> '',
    'PAYMENT_CURRENCY'  => 'NGN',

    'PAYSTACK_SECRET_KEY'   => '',
    'PAYSTACK_PUBLIC_KEY'   => '',
    'STRIPE_SECRET_KEY'     => '',
    'STRIPE_PUBLISHABLE_KEY'=> '',
    'STRIPE_WEBHOOK_SECRET' => '',

    'PAYMENTS_BANK_NAME'         => '',
    'PAYMENTS_BANK_ACCOUNT_NAME' => '',
    'PAYMENTS_BANK_ACCOUNT_NUMBER'=> '',
    'PAYMENTS_BANK_INSTRUCTIONS' => '',

    // --- Call / room settings -------------------------------------------
    'ROOM_ID_BYTES'     => 16,         // 16 bytes = 128 bits of entropy
    'SIGNAL_TTL_SECONDS'=> 120,        // signals are short lived

    // --- Identity verification (NIN / vNIN) ------------------------------
    'VERIFICATION_ENABLED'         => true,
    'VERIFICATION_DEFAULT_PROVIDER' => 'mock',    // prembly | dojah | verifyme | smile_identity | nimc | mock
    'VERIFICATION_MOCK_AUTO_VERIFY'=> true,       // dev / test only

    // Prembly
    'VERIFICATION_PREMBLY_API_KEY' => '',
    'VERIFICATION_PREMBLY_API_URL' => '',
    // Dojah
    'VERIFICATION_DOJAH_API_KEY'   => '',
    'VERIFICATION_DOJAH_API_URL'   => '',
    // VerifyMe
    'VERIFICATION_VERIFYME_API_KEY'=> '',
    'VERIFICATION_VERIFYME_API_URL'=> '',
    // Smile Identity
    'VERIFICATION_SMILE_API_KEY'   => '',
    'VERIFICATION_SMILE_API_URL'   => '',
    'VERIFICATION_SMILE_PARTNER_ID'=> '',
    // NIMC (direct integration - future)
    'VERIFICATION_NIMC_API_KEY'    => '',
    'VERIFICATION_NIMC_API_URL'    => '',

    // --- Misc -----------------------------------------------------------
    'MAINTENANCE_MODE'  => false,
    'CRON_SECRET'       => '',

    // --- The health report ------------------------------------------------
    // The summary of GET /api/v1/health is public. The detailed report needs
    // this token: it names the tables, the flags and the endpoints.
    'HEALTHCHECK_ENABLED' => true,
    'HEALTHCHECK_TOKEN'   => '',
    // Point this at another file to override the rate limits without
    // touching the core configuration (useful for testing and for
    // hosting plans that need different limits).
    'RATE_LIMITS_PATH'  => '',

    // --- Browser push (Web Push) ---------------------------------------
    // The public key is handed to the browser, the private key stays here.
    'VAPID_PUBLIC_KEY'  => '',
    'VAPID_PRIVATE_KEY' => '',
    'VAPID_SUBJECT'     => 'mailto:admin@example.com',

    // --- Push to a phone (FCM / APNs) ------------------------------------
    // The server talks to the two transports of the phones directly: no
    // OneSignal, no Pusher, no Firebase Admin SDK.
    //
    // FCM: the id of the project and the service account. The account is
    // either the whole JSON of the service account (the usual way) or the
    // two parts of it, for a host that cannot hold a JSON file with a key
    // in it.
    'FCM_PROJECT_ID'          => '',
    'FCM_SERVICE_ACCOUNT_JSON' => '',
    'FCM_CLIENT_EMAIL'        => '',
    'FCM_PRIVATE_KEY'         => '',
    'FCM_CHANNEL_ID'          => 'jiso_messages',

    // APNs: the key id, the team id, the bundle id of the app and the
    // contents of the .p8 file (the "-----BEGIN PRIVATE KEY-----" one).
    'APNS_KEY_ID'    => '',
    'APNS_TEAM_ID'   => '',
    'APNS_BUNDLE_ID' => '',
    'APNS_PRIVATE_KEY' => '',

    // --- The links of the website that open the app ----------------------
    // The fingerprint of the signing key of the app (SHA-256, the one
    // the store shows). More than one may be given, separated by a comma
    // or a space: the key of the store and the key of the phone that
    // installs the builds by hand.
    'ANDROID_PACKAGE_NAME'       => '',
    'ANDROID_SHA256_FINGERPRINTS' => '',
    'IOS_TEAM_ID'                 => '',
    'IOS_BUNDLE_ID'               => '',
];
