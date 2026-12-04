<?php

namespace Fed;

/** The JSON documents other servers read to find and follow the account. */
class Actor
{
    public static function id(): string
    {
        return Config::publicOrigin() . '/ap/' . Config::username();
    }

    public static function keyId(): string
    {
        return self::id() . '#main-key';
    }

    public static function sharedInbox(): string
    {
        return Config::publicOrigin() . '/ap/inbox';
    }

    /** Answers a WebFinger query, or null when the resource is not this account. */
    public static function webfinger(string $resource): ?array
    {
        $resource = trim($resource);
        $acct = 'acct:' . Config::username() . '@' . Config::publicHost();
        $known = [$acct, self::id(), rtrim(Config::profileUrl(), '/'), Config::publicOrigin() . '/@' . Config::username()];
        $candidate = strtolower(rtrim($resource, '/'));
        $matches = false;
        foreach ($known as $k) {
            if ($candidate === strtolower(rtrim($k, '/'))) {
                $matches = true;
            }
        }
        if (!$matches) {
            return null;
        }
        return [
            'subject' => $acct,
            'aliases' => [self::id(), Config::profileUrl()],
            'links' => [
                ['rel' => 'self', 'type' => 'application/activity+json', 'href' => self::id()],
                ['rel' => 'http://webfinger.net/rel/profile-page', 'type' => 'text/html', 'href' => Config::profileUrl()],
            ],
        ];
    }

    public static function document(?Store $store = null): array
    {
        $store ??= Store::open();
        $id = self::id();
        $doc = [
            '@context' => [
                'https://www.w3.org/ns/activitystreams',
                'https://w3id.org/security/v1',
                [
                    'manuallyApprovesFollowers' => 'as:manuallyApprovesFollowers',
                    'toot' => 'http://joinmastodon.org/ns#',
                    'discoverable' => 'toot:discoverable',
                    'indexable' => 'toot:indexable',
                    'alsoKnownAs' => ['@id' => 'as:alsoKnownAs', '@type' => '@id'],
                    'schema' => 'http://schema.org#',
                    'PropertyValue' => 'schema:PropertyValue',
                    'value' => 'schema:value',
                ],
            ],
            'id' => $id,
            'type' => 'Person',
            'preferredUsername' => Config::username(),
            'name' => Config::displayName(),
            'summary' => Config::summary() === '' ? '' : '<p>' . e(Config::summary()) . '</p>',
            'url' => Config::profileUrl(),
            'inbox' => $id . '/inbox',
            'outbox' => $id . '/outbox',
            'followers' => $id . '/followers',
            'following' => $id . '/following',
            'endpoints' => ['sharedInbox' => self::sharedInbox()],
            'manuallyApprovesFollowers' => false,
            'discoverable' => true,
            'indexable' => true,
            'published' => $store->get('created_at') ?? gmdate('Y-m-d\TH:i:s\Z'),
            'attachment' => [[
                'type' => 'PropertyValue',
                'name' => 'Website',
                'value' => '<a href="' . e(Config::profileUrl()) . '" rel="me nofollow noopener" target="_blank">' . e(preg_replace('#^https?://|/$#', '', Config::profileUrl())) . '</a>',
            ]],
            'publicKey' => [
                'id' => self::keyId(),
                'owner' => $id,
                'publicKeyPem' => Keys::publicPem($store),
            ],
        ];
        // Images uploaded in the admin win over FED_ICON / FED_HEADER.
        $icon = $store->get('icon_url') ?? Config::iconUrl();
        $header = $store->get('header_url') ?? Config::headerUrl();
        if ($icon !== '') {
            $doc['icon'] = ['type' => 'Image', 'url' => $icon];
        }
        if ($header !== '') {
            $doc['image'] = ['type' => 'Image', 'url' => $header];
        }
        if (Config::alsoKnownAs() !== []) {
            $doc['alsoKnownAs'] = Config::alsoKnownAs();
        }
        return $doc;
    }

    /** An OrderedCollection given only as a count (followers and following are not listed publicly). */
    public static function collection(string $id, int $total, array $items = []): array
    {
        $doc = ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => $id, 'type' => 'OrderedCollection', 'totalItems' => $total];
        if ($items !== [] || $total === 0) {
            $doc['orderedItems'] = $items;
        }
        return $doc;
    }

    public static function nodeinfoLinks(): array
    {
        return ['links' => [['rel' => 'http://nodeinfo.diaspora.software/ns/schema/2.1', 'href' => Config::publicOrigin() . '/ap/nodeinfo/2.1']]];
    }

    public static function nodeinfo(): array
    {
        return [
            'version' => '2.1',
            'software' => ['name' => 'pabs-fed', 'version' => '0.1.0', 'homepage' => Config::appUrl()],
            'protocols' => ['activitypub'],
            'services' => ['inbound' => [], 'outbound' => []],
            'openRegistrations' => false,
            'usage' => ['users' => ['total' => 1, 'activeMonth' => 1, 'activeHalfyear' => 1], 'localPosts' => 0],
            'metadata' => ['nodeName' => Config::displayName()],
        ];
    }

    public static function hostMeta(): string
    {
        $template = e(Config::publicOrigin() . '/.well-known/webfinger?resource={uri}');
        return '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<XRD xmlns="http://docs.oasis-open.org/ns/xri/xrd-1.0"><Link rel="lrdd" type="application/jrd+json" template="' . $template . '"/></XRD>' . "\n";
    }
}
