<?php
// Copy this file to config.php and fill it in. config.php is ignored by git.
// Every setting can instead come from an environment variable named STUDIO_ plus the key in capitals,
// for example STUDIO_S3_SECRET or STUDIO_OIDC_ALLOWED_EMAILS (lists are comma-separated).
return [
    // Where stories are published. Studio itself is at this address + "studio/".
    'site_url' => 'https://interactives.lifeofpablo.com/',
    'site_name' => 'Interactives',
    'author' => 'Pablo Morales',
    'avatar' => 'https://static.lifeofpablo.com/pabs-cropped.jpg',

    // The navigation bar on every published post. Use full URLs: stories live on a different host.
    'home' => 'https://lifeofpablo.com/',
    'nav' => [
        ['Blog', 'https://lifeofpablo.com/blog'],
        ['Photography', 'https://lifeofpablo.com/photography'],
        ['Now', 'https://lifeofpablo.com/now'],
    ],
    'webmention' => 'https://indieauth.lifeofpablo.com/webmention.php',
    'lang' => 'en',

    /* ----- Signing in: OIDC, a password, or both ----- */

    // OIDC (Kanidm). Create an OAuth2 client with this redirect URL: {site_url}studio/oidc.php
    'oidc_issuer' => '',            // e.g. https://idm.lifeofpablo.com/oauth2/openid/interactives-studio
    'oidc_client_id' => '',         // e.g. interactives-studio
    'oidc_client_secret' => '',     // Leave empty for a public client (PKCE only).
    'oidc_allowed_emails' => [],    // Only these accounts get in, e.g. ['you@example.com']
    'oidc_allowed_subjects' => [],  // Or allow by the provider's subject id.
    'oidc_label' => 'Sign in with Kanidm',

    // Password. Make a hash with: php -r 'echo password_hash(readline("Password: "), PASSWORD_DEFAULT), "\n";'
    // Leave it empty to allow OIDC only.
    'password_hash' => '',

    /* ----- Uploads ----- */

    // "local" keeps uploads in www/media. "s3" sends them to a Backblaze B2 bucket through its S3 API.
    'media_storage' => 'local',
    's3_endpoint' => 'https://s3.us-east-005.backblazeb2.com',
    's3_region' => 'us-east-005',
    's3_bucket' => 'lifeofpablo',
    's3_key_id' => '',              // A B2 application key limited to this bucket (keyID).
    's3_secret' => '',              // Its applicationKey.
    's3_prefix' => 'interactives',  // Folder inside the bucket.
    'media_url' => 'https://static.lifeofpablo.com', // Public address that serves the bucket.

    // Also raise upload_max_filesize and post_max_size in studio/.user.ini to match.
    'max_upload_mb' => 40,

    // Where posts and revisions are stored. Keep it out of public reach (see nginx/default.conf).
    // 'data_dir' => __DIR__ . '/data',
];
