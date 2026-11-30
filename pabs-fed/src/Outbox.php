<?php

namespace Fed;

/** The account's outbox: the site's public posts as Creates (and boosts), newest first, 20 a page. */
class Outbox
{
    public const PER_PAGE = 20;

    public static function page(Store $store, int $page): array
    {
        $id = Actor::id() . '/outbox';
        $total = $store->publicPostCount();
        if ($page < 1) {
            $doc = ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => $id, 'type' => 'OrderedCollection', 'totalItems' => $total];
            if ($total > 0) {
                $doc['first'] = $id . '?page=1';
                $doc['last'] = $id . '?page=' . max(1, (int) ceil($total / self::PER_PAGE));
            } else {
                $doc['orderedItems'] = [];
            }
            return $doc;
        }
        $items = [];
        foreach ($store->publicPosts(self::PER_PAGE, ($page - 1) * self::PER_PAGE) as $post) {
            $doc = json_decode($post['doc'], true);
            unset($doc['@context']);
            $items[] = $post['type'] === 'Announce' ? $doc : Publisher::create($doc);
        }
        foreach ($items as &$item) {
            unset($item['@context']);
        }
        $doc = ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => $id . '?page=' . $page, 'type' => 'OrderedCollectionPage', 'partOf' => $id, 'orderedItems' => $items];
        if ($page * self::PER_PAGE < $total) {
            $doc['next'] = $id . '?page=' . ($page + 1);
        }
        if ($page > 1) {
            $doc['prev'] = $id . '?page=' . ($page - 1);
        }
        return $doc;
    }
}
