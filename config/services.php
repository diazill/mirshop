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

    // Server toko online (Next.js): header X-Storefront-Key untuk batas request katalog publik yang lebih tinggi.
    // Juga: X-Client-IP dari server itu dipercaya sebagai IP pengunjung (rate limit, audit log).
    'storefront' => [
        'key' => env('STOREFRONT_API_KEY'),
        'per_minute' => (int) env('STOREFRONT_API_PER_MINUTE', 1200),
        // Alamat toko online untuk tautan di email pelanggan (verifikasi email, reset kata sandi).
        'url' => env('STOREFRONT_URL', 'https://www.mirpakanternak.store'),
    ],

    // Pesanan online: bukti bayar disimpan privat (bukan disk publik), dibaca lewat API/dashboard yang memeriksa akses.
    'orders' => [
        'proof_disk' => env('ORDER_PROOF_DISK', 'local'),
    ],

    // Login Google akun toko online: id_token dari Google Sign-In harus ber-`aud` client ID ini. Kosong = fitur mati.
    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
    ],

    // Pengirim OTP WhatsApp. `log` hanya untuk lokal/tes (kode ditulis ke log); di produksi ditolak
    // sampai owner memilih layanan (Fonnte, Wablas, WhatsApp Cloud API, …) dan driver-nya dibuat.
    'whatsapp' => [
        'driver' => env('WHATSAPP_DRIVER', 'log'),
    ],

    // Rilis aplikasi HP dari GitHub Releases: webhook (secret wajib sama dengan di GitHub) dan repo yang dicatat.
    'github' => [
        'webhook_secret' => env('GITHUB_WEBHOOK_SECRET'),
        'kasir_repo' => env('GITHUB_KASIR_REPO', 'diazill/mir-kasir'),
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

];
