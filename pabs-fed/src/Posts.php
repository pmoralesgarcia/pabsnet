<?php

namespace Fed;

/**
 * Reads the website's RSS feeds and turns each post's HTML into what a fediverse object needs.
 * The site stays the source of truth: nothing here is sent until it is live there.
 */
class Posts
{
    public const MAX_ATTACHMENTS = 4;
    public const MAX_CONTENT = 100000;

    /** @return array<int, array{url:string, title:string, published:int, html:string}> Oldest first. */
    public static function parseFeed(string $xml): array
    {
        $previous = libxml_use_internal_errors(true);
        $feed = simplexml_load_string($xml, \SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if ($feed === false || !isset($feed->channel)) {
            throw new \RuntimeException('Not an RSS feed');
        }
        $items = [];
        foreach ($feed->channel->item as $item) {
            $url = trim((string) $item->link);
            $published = strtotime((string) $item->pubDate);
            if (!str_starts_with($url, Config::publicOrigin() . '/') || $published === false) {
                continue; // Only the site's own posts, with a date.
            }
            $html = (string) $item->children('content', true)->encoded;
            $items[] = ['url' => $url, 'title' => trim((string) $item->title), 'published' => $published, 'html' => $html !== '' ? $html : (string) $item->description];
        }
        usort($items, fn($a, $b) => $a['published'] <=> $b['published']);
        return $items;
    }

    public static function idFor(string $url): string
    {
        return substr(hash('sha256', $url), 0, 20);
    }

    public static function isArticle(string $url): bool
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        foreach (Config::articlePaths() as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Cleans a post's HTML and finds what kind of post it is.
     * @return array{html:string, html_without_context:string, attachments:array, context:?array{kind:string, url:string}, checkin:bool}
     */
    public static function analyse(string $html): array
    {
        $dom = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8"?><div id="pabs-fed-root">' . $html . '</div>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $xp = new \DOMXPath($dom);
        $root = $xp->query('//*[@id="pabs-fed-root"]')->item(0);
        if ($root === null) {
            return ['html' => '', 'html_without_context' => '', 'attachments' => [], 'context' => null, 'checkin' => false];
        }
        $has = fn(string $class) => "contains(concat(' ', normalize-space(@class), ' '), ' $class ')";
        $remove = function (string $query) use ($xp, $root) {
            foreach (iterator_to_array($xp->query($query, $root)) as $node) {
                $node->parentNode?->removeChild($node);
            }
        };

        $remove('.//script | .//style | .//iframe | .//object | .//embed | .//form | .//noscript | .//template');
        // Exact coordinates and maps stay on the website. The venue's name and town are kept.
        $remove(".//*[{$has('p-latitude')} or {$has('p-longitude')} or {$has('p-altitude')} or {$has('note-map')} or {$has('u-geo')} or {$has('h-geo')}]");

        $context = null;
        foreach (['u-in-reply-to' => 'reply', 'u-like-of' => 'like', 'u-repost-of' => 'repost'] as $class => $kind) {
            $link = $xp->query(".//a[{$has($class)}][@href]", $root)->item(0);
            if ($link !== null && $context === null) {
                $context = ['kind' => $kind, 'url' => self::absolute($link->getAttribute('href'))];
            }
        }
        $checkin = $xp->query(".//*[{$has('p-checkin')}]", $root)->length > 0;

        $attachments = [];
        foreach (iterator_to_array($xp->query('.//img[@src]', $root)) as $img) {
            $src = self::absolute($img->getAttribute('src'));
            if (str_starts_with($src, 'https://') && count($attachments) < self::MAX_ATTACHMENTS) {
                $attachments[] = ['type' => 'Image', 'mediaType' => self::mediaType($src), 'url' => $src, 'name' => trim($img->getAttribute('alt'))];
            }
            $img->parentNode?->removeChild($img);
        }
        foreach (iterator_to_array($xp->query('.//*[@href] | .//*[@src]', $root)) as $node) {
            foreach (['href', 'src'] as $attr) {
                if ($node->hasAttribute($attr)) {
                    $value = self::absolute($node->getAttribute($attr));
                    preg_match('#^(https?:|mailto:)#i', $value) ? $node->setAttribute($attr, $value) : $node->removeAttribute($attr);
                }
            }
        }
        foreach (iterator_to_array($xp->query('.//@*', $root)) as $attr) {
            if ($attr->nodeName === 'style' || str_starts_with(strtolower($attr->nodeName), 'on')) {
                $attr->ownerElement->removeAttribute($attr->nodeName);
            }
        }
        $html = self::inner($dom, $root);
        foreach (iterator_to_array($xp->query(".//*[{$has('note-context')}]", $root)) as $node) {
            $node->parentNode?->removeChild($node);
        }
        return ['html' => $html, 'html_without_context' => self::inner($dom, $root), 'attachments' => $attachments, 'context' => $context, 'checkin' => $checkin];
    }

    private static function inner(\DOMDocument $dom, \DOMNode $root): string
    {
        $out = '';
        foreach ($root->childNodes as $child) {
            $out .= $dom->saveHTML($child);
        }
        // Empty paragraphs are what is left where images were.
        $out = preg_replace('#<p>\s*</p>#', '', $out);
        return trim(preg_replace("/\n{2,}/", "\n", $out));
    }

    public static function absolute(string $url): string
    {
        $url = trim($url);
        if ($url === '' || preg_match('#^[a-z][a-z0-9+.-]*:#i', $url)) {
            return $url;
        }
        return SafeHttp::resolveUrl(Config::publicOrigin() . '/', $url);
    }

    private static function mediaType(string $url): string
    {
        return match (strtolower(pathinfo((string) parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION))) {
            'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp', 'avif' => 'image/avif', default => 'image/jpeg',
        };
    }

    /** The object for a note or article. $extra adds inReplyTo, cc and tags for replies. */
    public static function object(array $item, array $analysis, bool $withContext, array $extra = []): array
    {
        $id = Actor::id() . '/posts/' . self::idFor($item['url']);
        $article = self::isArticle($item['url']);
        $content = $withContext ? $analysis['html'] : $analysis['html_without_context'];
        if (strlen($content) > self::MAX_CONTENT) {
            $content = '<p><a href="' . e($item['url']) . '">' . e($item['title'] ?: $item['url']) . '</a></p>';
        }
        $doc = [
            'id' => $id,
            'type' => $article ? 'Article' : 'Note',
            'attributedTo' => Actor::id(),
            'url' => $item['url'],
            'published' => gmdate('Y-m-d\TH:i:s\Z', $item['published']),
            'to' => [Activities::PUBLIC],
            'cc' => array_values(array_unique(array_merge([Actor::id() . '/followers'], $extra['cc'] ?? []))),
            'content' => $content,
            'sensitive' => false,
        ];
        if ($article && $item['title'] !== '') {
            $doc['name'] = $item['title'];
        }
        if (!$article && $analysis['attachments'] !== []) {
            $doc['attachment'] = $analysis['attachments'];
        }
        if (isset($extra['inReplyTo'])) {
            $doc['inReplyTo'] = $extra['inReplyTo'];
        }
        if (isset($extra['tag'])) {
            $doc['tag'] = $extra['tag'];
        }
        return $doc;
    }

    /** What decides whether a post changed, so edits are sent and nothing else is. */
    public static function hash(array $item, array $analysis): string
    {
        return hash('sha256', json_encode([$item['title'], $analysis['html'], $analysis['attachments']]));
    }
}
