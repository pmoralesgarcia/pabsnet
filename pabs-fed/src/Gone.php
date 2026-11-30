<?php

namespace Fed;

/**
 * Answers for the old Mastodon at social.lifeofpablo.com. Its keys and database are lost, so the
 * kindest thing is a clear 410 Gone on every address: servers that refetch the old account learn
 * it was deleted, and people who click an old link are told where the account is now.
 */
class Gone
{
    public static function respond(string $host, string $path, string $accept): never
    {
        http_response_code(410);
        header('Cache-Control: public, max-age=86400');
        header('X-Content-Type-Options: nosniff');
        if (str_starts_with($path, '/.well-known/') || preg_match('#application/(activity\+json|ld\+json|jrd\+json|json)#i', $accept)) {
            $id = 'https://' . $host . $path;
            header('Content-Type: application/activity+json; charset=utf-8');
            echo json_encode(['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => $id, 'type' => 'Tombstone'], JSON_UNESCAPED_SLASHES);
            exit;
        }
        header('Content-Type: text/html; charset=utf-8');
        header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'");
        $profile = e(Actor::id());
        echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>This server has closed</title>'
            . '<style>body{font:1.1rem/1.5 system-ui,sans-serif;max-width:34rem;margin:4rem auto;padding:0 1rem}</style></head><body>'
            . '<h1>This server has closed</h1><p>The Mastodon server that used to be here is gone, along with its posts.</p>'
            . '<p>You can find me at <a href="' . e(Config::profileUrl()) . '">' . e(preg_replace('#^https?://|/$#', '', Config::profileUrl())) . '</a>, and on the fediverse as <strong>' . e(Config::handle()) . '</strong>.</p>'
            . '<p><small>Fediverse address: <code>' . $profile . '</code></small></p></body></html>';
        exit;
    }
}
