<?php
// Dependency-free tests: php tests/run.php
// Unit tests first, then the app and a fake OIDC/IndieAuth provider under PHP's built-in server.

$dir = sys_get_temp_dir() . '/pabs-fed-test-' . bin2hex(random_bytes(4));
mkdir($dir);
$env = [
    'FED_PUBLIC_URL' => 'https://lifeofpablo.test',
    'FED_APP_URL' => 'https://fed.lifeofpablo.test/',
    'FED_USERNAME' => 'pablo',
    'FED_NAME' => 'Pablo Test',
    'FED_SUMMARY' => 'Hi <there>',
    'FED_DB_PATH' => "$dir/fed.sqlite",
    'FED_GONE_HOSTS' => 'social.lifeofpablo.test',
    'FED_ALSO_KNOWN_AS' => 'https://old.example/users/pablo',
    'FED_RATE_PATH' => $dir,
];
foreach ($env as $k => $v) putenv("$k=$v");
require __DIR__ . '/../src/bootstrap.php';

use Fed\{Activities, Actor, App, Avatars, Config, HttpSignature, Inbox, Interactions, Keys, Media, Oidc, Outbox, Posts, Publisher, Remote, Store, Worker};

$fail = 0; $n = 0;
function t(string $name, bool $ok): void { global $fail, $n; $n++; if (!$ok) { $fail++; echo "FAIL: $name\n"; } }
function throws(callable $f): bool { try { $f(); return false; } catch (\RuntimeException) { return true; } }

// ---- WebFinger -------------------------------------------------------------------------------
$wf = Actor::webfinger('acct:pablo@lifeofpablo.test');
t('webfinger subject', $wf['subject'] === 'acct:pablo@lifeofpablo.test');
t('webfinger self link', $wf['links'][0] === ['rel' => 'self', 'type' => 'application/activity+json', 'href' => 'https://lifeofpablo.test/ap/pablo']);
foreach (['acct:PABLO@LifeOfPablo.test', 'https://lifeofpablo.test/ap/pablo', 'https://lifeofpablo.test/', 'https://lifeofpablo.test/@pablo'] as $r) t("webfinger resolves $r", Actor::webfinger($r) !== null);
foreach (['acct:other@lifeofpablo.test', 'acct:pablo@social.lifeofpablo.test', 'acct:pablo@evil.test', 'https://evil.test/ap/pablo', ''] as $r) t("webfinger refuses $r", Actor::webfinger($r) === null);

// ---- Actor -----------------------------------------------------------------------------------
$store = Store::open();
$actor = Actor::document($store);
t('actor id on the website', $actor['id'] === 'https://lifeofpablo.test/ap/pablo');
t('actor is a Person', $actor['type'] === 'Person' && $actor['preferredUsername'] === 'pablo');
t('inboxes', $actor['inbox'] === $actor['id'] . '/inbox' && $actor['endpoints']['sharedInbox'] === 'https://lifeofpablo.test/ap/inbox');
t('key belongs to actor', $actor['publicKey']['id'] === $actor['id'] . '#main-key' && $actor['publicKey']['owner'] === $actor['id']);
t('key is a public PEM', str_starts_with($actor['publicKey']['publicKeyPem'], '-----BEGIN PUBLIC KEY-----'));
t('summary escaped', $actor['summary'] === '<p>Hi &lt;there&gt;</p>');
t('alsoKnownAs', $actor['alsoKnownAs'] === ['https://old.example/users/pablo']);
t('profile url', $actor['url'] === 'https://lifeofpablo.test/');
t('key is stable', Keys::publicPem($store) === Actor::document($store)['publicKey']['publicKeyPem']);
t('key survives reopening', (new Store("$dir/fed.sqlite"))->get('public_key') === Keys::publicPem($store));
t('fingerprint format', preg_match('/^([0-9A-F]{2}:){31}[0-9A-F]{2}$/', Keys::fingerprint($store)) === 1);
t('nodeinfo', Actor::nodeinfo()['software']['name'] === 'pabs-fed' && Actor::nodeinfo()['openRegistrations'] === false);
t('nodeinfo link', Actor::nodeinfoLinks()['links'][0]['href'] === 'https://lifeofpablo.test/ap/nodeinfo/2.1');
t('empty collection', Actor::collection('x', 0) === ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => 'x', 'type' => 'OrderedCollection', 'totalItems' => 0, 'orderedItems' => []]);
t('browsers get html', App::wantsHtml('text/html,application/xhtml+xml') && !App::wantsHtml('application/activity+json') && !App::wantsHtml('*/*') && !App::wantsHtml('application/ld+json; profile="https://www.w3.org/ns/activitystreams", text/html;q=0.1'));

// ---- HTTP signatures -------------------------------------------------------------------------
$remote = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
openssl_pkey_export($remote, $remotePriv);
$remotePub = openssl_pkey_get_details($remote)['key'];
$body = '{"type":"Follow"}';
$signed = function (string $url, ?string $b, ?int $at = null) use ($remotePriv) {
    $h = [];
    foreach (HttpSignature::sign('POST', $url, $b, 'https://remote.example/users/a#main-key', $remotePriv, $at) as $line) {
        [$k, $v] = explode(':', $line, 2);
        $h[strtolower($k)] = trim($v);
    }
    return $h;
};
$h = $signed('https://lifeofpablo.test/ap/pablo/inbox', $body);
t('signature round-trip', HttpSignature::verify('POST', '/ap/pablo/inbox', $h, $body, $remotePub));
// Arrives through the proxy, so the Host header says fed.*, but it was signed for the website.
t('verifies against the public host, not the Host header', HttpSignature::verify('POST', '/ap/pablo/inbox', ['host' => 'fed.lifeofpablo.test'] + $h, $body, $remotePub));
$other = $signed('https://fed.lifeofpablo.test/ap/pablo/inbox', $body);
t('signed for another host refused', !HttpSignature::verify('POST', '/ap/pablo/inbox', $other, $body, $remotePub));
t('other path refused', !HttpSignature::verify('POST', '/ap/inbox', $h, $body, $remotePub));
t('changed body refused', !HttpSignature::verify('POST', '/ap/pablo/inbox', $h, '{"type":"Undo"}', $remotePub));
t('wrong key refused', !HttpSignature::verify('POST', '/ap/pablo/inbox', $h, $body, Keys::publicPem($store)));
t('old date refused', !HttpSignature::verify('POST', '/ap/pablo/inbox', $signed('https://lifeofpablo.test/ap/pablo/inbox', $body, time() - 600), $body, $remotePub));
$noDigest = $h;
$noDigest['signature'] = preg_replace('/headers="[^"]*"/', 'headers="(request-target) host date"', $h['signature']);
t('body without digest coverage refused', !HttpSignature::verify('POST', '/ap/pablo/inbox', $noDigest, $body, $remotePub));
t('parse keyId', HttpSignature::parse($h['signature'])['keyId'] === 'https://remote.example/users/a#main-key');
t('parse junk', HttpSignature::parse('nonsense') === null && HttpSignature::parse(null) === null);
$own = [];
foreach (HttpSignature::sign('POST', 'https://lifeofpablo.test/ap/inbox', $body, Actor::keyId(), Keys::privatePem($store)) as $line) { [$k, $v] = explode(':', $line, 2); $own[strtolower($k)] = trim($v); }
t('own key signs and verifies', HttpSignature::verify('POST', '/ap/inbox', $own, $body, Keys::publicPem($store)));

// ---- Inbox screening -------------------------------------------------------------------------
$follow = json_encode(['id' => 'https://remote.example/f/1', 'type' => 'Follow', 'actor' => 'https://remote.example/users/a', 'object' => Actor::id()]);
$sh = $signed('https://lifeofpablo.test/ap/pablo/inbox', $follow);
t('follow queued', Inbox::receive('application/activity+json', $follow, $sh, '1.2.3.4', $store) === [202, 'Accepted'] && $store->pendingCount() === 1);
Inbox::receive('application/activity+json', $follow, $sh, '1.2.3.4', $store);
t('same activity queued once', $store->pendingCount() === 1);
t('unsigned refused', Inbox::receive('application/activity+json', $follow, [], '1.2.3.4', $store)[0] === 401);
t('wrong type refused', Inbox::receive('text/plain', $follow, $sh, '1.2.3.4', $store)[0] === 415);
t('too big refused', Inbox::receive('application/activity+json', str_repeat('a', Inbox::MAX_BODY + 1), $sh, '1.2.3.4', $store)[0] === 413);
t('non-activity refused', Inbox::receive('application/activity+json', '{"hello":1}', $sh, '1.2.3.4', $store)[0] === 400);
$spoof = json_encode(['type' => 'Follow', 'actor' => 'https://victim.example/users/b', 'object' => Actor::id()]);
t('actor on another server than the key refused', Inbox::receive('application/activity+json', $spoof, $sh, '1.2.3.4', $store)[0] === 401);
$delete = json_encode(['type' => 'Delete', 'actor' => 'https://remote.example/users/a', 'object' => 'https://remote.example/users/a']);
t('account deletions dropped', Inbox::receive('application/ld+json; profile="https://www.w3.org/ns/activitystreams"', $delete, $sh, '1.2.3.4', $store) === [202, 'Accepted'] && $store->pendingCount() === 1);

// ---- Admin config ----------------------------------------------------------------------------
putenv('FED_ADMIN_AUTH=oidc,indieauth,password');
t('nothing configured, no methods', Config::adminMethods() === []);
putenv('FED_ADMIN_PASSWORD_HASH=' . password_hash('correct horse battery', PASSWORD_BCRYPT));
t('password once a hash is set', Config::adminMethods() === ['password']);
putenv('FED_OIDC_ISSUER=https://idm.example'); putenv('FED_OIDC_CLIENT_ID=fed');
t('oidc needs an allow-list', Config::adminMethods() === ['password']);
putenv('FED_OIDC_ALLOWED_EMAILS=Pablo@Example.com');
t('oidc with an allow-list', Config::adminMethods() === ['oidc', 'password']);
putenv('FED_ADMIN_AUTH=oidc');
t('methods can be switched off', Config::adminMethods() === ['oidc']);
t('allowed email', Oidc::authorize(['sub' => 'x', 'email' => 'pablo@example.com']) === 'pablo@example.com');
t('unverified email refused', throws(fn() => Oidc::authorize(['sub' => 'x', 'email' => 'pablo@example.com', 'email_verified' => false])));
t('other email refused', throws(fn() => Oidc::authorize(['sub' => 'x', 'email' => 'someone@example.com'])));
putenv('FED_OIDC_ALLOWED_SUBJECTS=abc-123');
t('allowed subject', Oidc::authorize(['sub' => 'abc-123']) === 'abc-123');
$claims = ['iss' => 'https://idm.example', 'aud' => 'fed', 'exp' => time() + 60, 'nonce' => 'n1'];
$disc = ['issuer' => 'https://idm.example'];
t('good claims pass', !throws(fn() => Oidc::checkClaims($claims, $disc, 'n1')));
foreach (['iss' => 'https://evil.example', 'aud' => 'other', 'exp' => time() - 1, 'nonce' => 'n2'] as $k => $bad) t("bad $k refused", throws(fn() => Oidc::checkClaims([$k => $bad] + $claims, $disc, 'n1')));
t('missing nonce refused', throws(fn() => Oidc::checkClaims(array_diff_key($claims, ['nonce' => 1]), $disc, 'n1')));
t('aud list accepted', !throws(fn() => Oidc::checkClaims(['aud' => ['x', 'fed']] + $claims, $disc, 'n1')));
foreach (['FED_ADMIN_AUTH', 'FED_ADMIN_PASSWORD_HASH', 'FED_OIDC_ISSUER', 'FED_OIDC_CLIENT_ID', 'FED_OIDC_ALLOWED_EMAILS', 'FED_OIDC_ALLOWED_SUBJECTS'] as $k) putenv($k);


// ---- Worker: verifying and acting on the queue ----------------------------------------------
// A fake fediverse: remote actors served from memory, deliveries recorded.
$remoteActors = [];
$posted = [];
$down = false;
$deliveryStatus = 202;
Remote::$http = function (string $method, string $url, array $headers, ?string $body) use (&$remoteActors, &$posted, &$down, &$deliveryStatus) {
    if ($down) return null;
    if ($method === 'POST') { $posted[] = ['url' => $url, 'headers' => $headers, 'body' => $body]; return ['status' => $deliveryStatus, 'headers' => [], 'body' => '', 'url' => $url]; }
    $doc = $remoteActors[$url] ?? null;
    if ($doc === 'gone') return ['status' => 410, 'headers' => [], 'body' => '', 'url' => $url];
    return $doc === null ? ['status' => 404, 'headers' => [], 'body' => '', 'url' => $url] : ['status' => 200, 'headers' => [], 'body' => json_encode($doc), 'url' => $url];
};
$makeRemote = function (string $id) use (&$remoteActors) {
    $k = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($k, $priv);
    $host = parse_url($id, PHP_URL_HOST);
    $remoteActors[$id] = ['id' => $id, 'type' => 'Person', 'preferredUsername' => basename($id), 'name' => 'Remote ' . basename($id), 'inbox' => "$id/inbox",
        'endpoints' => ['sharedInbox' => "https://$host/inbox"], 'publicKey' => ['id' => "$id#main-key", 'owner' => $id, 'publicKeyPem' => openssl_pkey_get_details($k)['key']]];
    return $priv;
};
// Queues an activity exactly as the inbox would, signed by $priv.
$send = function (array $activity, string $priv, string $path = '/ap/pablo/inbox') use ($store) {
    $body = json_encode($activity);
    $h = ['content-type' => 'application/activity+json'];
    foreach (HttpSignature::sign('POST', 'https://lifeofpablo.test' . $path, $body, $activity['actor'] . '#main-key', $priv) as $line) { [$k, $v] = explode(':', $line, 2); $h[strtolower($k)] = trim($v); }
    $h['host'] = 'fed.lifeofpablo.test';
    return Inbox::receive('application/activity+json', $body, $h, '1.2.3.4', $store, $path);
};
$status = function (string $activityId) use ($store) {
    $pdo = new PDO('sqlite:' . Config::dbPath());
    $st = $pdo->prepare('SELECT status, error, tries FROM incoming WHERE activity_id = ?');
    $st->execute([$activityId]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
};

$alice = 'https://alice.example/users/alice';
$alicePriv = $makeRemote($alice);
// The phase 1 test Follow above is from remote.example, which this fake does not know: it fails cleanly.
$send(['id' => 'https://alice.example/f/1', 'type' => 'Follow', 'actor' => $alice, 'object' => Actor::id()], $alicePriv);
Worker::tick($store);
t('unknown key fails the row', $status('https://remote.example/f/1')['status'] === 'failed');
t('follow verified and accepted', $status('https://alice.example/f/1')['status'] === 'done' && $store->follower($alice) !== null);
t('follower gets shared inbox', $store->follower($alice)['shared_inbox'] === 'https://alice.example/inbox');
t('actor cached with handle', $store->actor($alice)['handle'] === '@alice@alice.example');
t('followers collection counts', Actor::collection('x', $store->followerCount())['totalItems'] === 1);
t('accept is sent on the next pass', count($posted) === 1 && $posted[0]['url'] === "$alice/inbox");
$accept = json_decode($posted[0]['body'], true);
t('accept names the follow', $accept['type'] === 'Accept' && $accept['object']['id'] === 'https://alice.example/f/1' && $accept['actor'] === Actor::id());
$ph = [];
foreach ($posted[0]['headers'] as $line) { [$k, $v] = explode(':', $line, 2); $ph[strtolower($k)] = trim($v); }
$ph['host'] = 'alice.example';
putenv('FED_PUBLIC_URL=https://alice.example'); // verify() checks against the receiving host
t('delivery is signed with the account key', HttpSignature::verify('POST', '/users/alice/inbox', $ph, $posted[0]['body'], Keys::publicPem($store)) && str_contains($ph['signature'], 'keyId="https://lifeofpablo.test/ap/pablo#main-key"'));
putenv('FED_PUBLIC_URL=https://lifeofpablo.test');
t('delivery marked sent', $store->recentDeliveries(1)[0]['status'] === 'sent');
Worker::tick($store);
t('nothing sent twice', count($posted) === 1);

// Forged: signed by Mallory, claiming to be Alice
$mallory = 'https://alice.example/users/mallory';
$malloryPriv = $makeRemote($mallory);
$body = json_encode(['id' => 'https://alice.example/forged', 'type' => 'Undo', 'actor' => $alice, 'object' => ['type' => 'Follow', 'actor' => $alice, 'object' => Actor::id()]]);
$h = ['content-type' => 'application/activity+json'];
foreach (HttpSignature::sign('POST', 'https://lifeofpablo.test/ap/inbox', $body, "$mallory#main-key", $malloryPriv) as $line) { [$k, $v] = explode(':', $line, 2); $h[strtolower($k)] = trim($v); }
Inbox::receive('application/activity+json', $body, $h, '1.2.3.4', $store, '/ap/inbox');
Worker::tick($store);
t('activity signed by someone else refused', $status('https://alice.example/forged')['status'] === 'failed' && $store->follower($alice) !== null);
// Tampered body
$tamper = ['id' => 'https://alice.example/t', 'type' => 'Undo', 'actor' => $alice, 'object' => ['type' => 'Follow']];
$h = ['content-type' => 'application/activity+json'];
foreach (HttpSignature::sign('POST', 'https://lifeofpablo.test/ap/inbox', '{"other":1}', "$alice#main-key", $alicePriv) as $line) { [$k, $v] = explode(':', $line, 2); $h[strtolower($k)] = trim($v); }
Inbox::receive('application/activity+json', json_encode($tamper), $h, '1.2.3.4', $store, '/ap/inbox');
Worker::tick($store);
t('bad signature refused', $status('https://alice.example/t')['status'] === 'failed' && str_contains((string) $status('https://alice.example/t')['error'], 'Signature'));

// Key rotation: the cached key is old, the worker fetches the new one
$alicePriv = $makeRemote($alice);
$send(['id' => 'https://alice.example/like/1', 'type' => 'Like', 'actor' => $alice, 'object' => 'https://lifeofpablo.test/x'], $alicePriv, '/ap/inbox');
Worker::tick($store);
t('rotated key fetched again', $status('https://alice.example/like/1')['status'] === 'ignored'); // verified; not one of your posts

// Remote server down: retried later, not failed
$bob = 'https://bob.example/users/bob';
$bobPriv = $makeRemote($bob);
$down = true;
$send(['id' => 'https://bob.example/f/1', 'type' => 'Follow', 'actor' => $bob, 'object' => Actor::id()], $bobPriv);
Worker::tick($store);
$row = $status('https://bob.example/f/1');
t('unreachable server retried', $row['status'] === 'pending' && (int) $row['tries'] === 1);
$down = false;
(new PDO('sqlite:' . Config::dbPath()))->exec('UPDATE incoming SET next_try_at = 0');
Worker::tick($store);
t('retry succeeds', $status('https://bob.example/f/1')['status'] === 'done' && $store->followerCount() === 2);
// A day-old queued activity (say, from before the worker ran) still verifies: its date is checked against when it arrived.
$old = json_encode(['id' => 'https://bob.example/like/old', 'type' => 'Like', 'actor' => $bob, 'object' => 'https://lifeofpablo.test/x']);
$h = ['content-type' => 'application/activity+json'];
foreach (HttpSignature::sign('POST', 'https://lifeofpablo.test/ap/inbox', $old, "$bob#main-key", $bobPriv, time() - 86400) as $line) { [$k, $v] = explode(':', $line, 2); $h[strtolower($k)] = trim($v); }
Inbox::receive('application/activity+json', $old, $h, '1.2.3.4', $store, '/ap/inbox');
(new PDO('sqlite:' . Config::dbPath()))->exec("UPDATE incoming SET received_at = received_at - 86400 WHERE activity_id = 'https://bob.example/like/old'");
Worker::tick($store);
t('day-old queued activity verifies', $status('https://bob.example/like/old')['status'] === 'ignored');

// Profile update fans out once per server
$posted = [];
$n2 = Activities::toFollowers(Activities::updateProfile($store), $store);
Worker::tick($store);
t('update goes to each server once', $n2 === 2 && count($posted) === 2 && in_array('https://alice.example/inbox', array_column($posted, 'url'), true));
t('update carries the profile', json_decode($posted[0]['body'], true)['object']['id'] === Actor::id());

// Undo Follow
$send(['id' => 'https://bob.example/undo/1', 'type' => 'Undo', 'actor' => $bob, 'object' => ['id' => 'https://bob.example/f/1', 'type' => 'Follow', 'actor' => $bob, 'object' => Actor::id()]], $bobPriv);
Worker::tick($store);
t('undo removes follower', $store->follower($bob) === null && $store->followerCount() === 1);

// Deleted account: its key now 410s, and that is enough
$remoteActors[$alice] = 'gone';
(new PDO('sqlite:' . Config::dbPath()))->exec('UPDATE actors SET fetched_at = 0');
$send(['id' => 'https://alice.example/del', 'type' => 'Delete', 'actor' => $alice, 'object' => $alice], $alicePriv);
Worker::tick($store);
t('deleted account removed', $status('https://alice.example/del')['status'] === 'done' && $store->follower($alice) === null);

// Delivery outcomes
$carol = 'https://carol.example/users/carol';
$store->addFollower($carol, "$carol/inbox", null, 'f');
$deliveryStatus = 500;
$store->queueDelivery("$carol/inbox", Activities::accept(['id' => 'x', 'actor' => $carol]));
Worker::tick($store);
$d = $store->recentDeliveries(1)[0];
t('5xx retried with backoff', $d['status'] === 'pending' && (int) $d['tries'] === 1);
$deliveryStatus = 410;
(new PDO('sqlite:' . Config::dbPath()))->exec('UPDATE outgoing SET next_try_at = 0');
Worker::tick($store);
t('410 gives up and drops the follower', $store->recentDeliveries(1)[0]['status'] === 'failed' && $store->follower($carol) === null);
$deliveryStatus = 400;
$store->queueDelivery("$carol/inbox", Activities::accept(['id' => 'y', 'actor' => $carol]));
Worker::tick($store);
t('4xx gives up', $store->recentDeliveries(1)[0]['status'] === 'failed');
$deliveryStatus = 202;

// Actor checks
t('key on another server refused', throws(fn() => Remote::parseActor(['id' => 'https://a.example/u', 'inbox' => 'https://a.example/u/inbox', 'publicKey' => ['id' => 'https://b.example/u#k', 'publicKeyPem' => Keys::publicPem($store)]], 'https://b.example/u#k')));
t('inbox on another server refused', throws(fn() => Remote::parseActor(['id' => 'https://a.example/u', 'inbox' => 'https://evil.example/inbox', 'publicKey' => ['id' => 'https://a.example/u#k', 'publicKeyPem' => Keys::publicPem($store)]], 'https://a.example/u#k')));
t('wrong key id refused', throws(fn() => Remote::parseActor(['id' => 'https://a.example/u', 'inbox' => 'https://a.example/u/inbox', 'publicKey' => ['id' => 'https://a.example/u#other', 'publicKeyPem' => Keys::publicPem($store)]], 'https://a.example/u#k')));
putenv('FED_BLOCKED_DOMAINS=blocked.example');
t('blocked server refused at the door', Inbox::receive('application/activity+json', '{"type":"Follow","actor":"https://sub.blocked.example/u"}', ['signature' => 'keyId="https://sub.blocked.example/u#k",signature="YQ=="'], '1.2.3.4', $store)[0] === 403);
t('lookalike not blocked', !Config::isBlocked('notblocked.example'));
putenv('FED_BLOCKED_DOMAINS');
Remote::$http = null;

// ---- Media ------------------------------------------------------------------------------------
$img = imagecreatetruecolor(8, 8);
ob_start(); imagejpeg($img); $jpeg = ob_get_clean();
$exif = "\xFF\xE1" . pack('n', 2 + 14) . "Exif\0\0GPSDATA!";
$withExif = substr($jpeg, 0, 2) . $exif . substr($jpeg, 2);
$clean = Media::stripMetadata($withExif, 'image/jpeg');
t('jpeg exif stripped', str_contains($withExif, 'GPSDATA') && !str_contains($clean, 'GPSDATA') && getimagesizefromstring($clean)[0] === 8);
ob_start(); imagepng($img); $png = ob_get_clean();
$text = 'tEXt' . "Comment\0secret";
$chunk = pack('N', strlen($text) - 4) . $text . pack('N', crc32($text));
$withText = substr($png, 0, -12) . $chunk . substr($png, -12);
$cleanPng = Media::stripMetadata($withText, 'image/png');
t('png text stripped', str_contains($withText, 'secret') && !str_contains($cleanPng, 'secret') && getimagesizefromstring($cleanPng)[0] === 8);
t('not an image refused', throws(fn() => Media::storeImage('icon', '<svg onload="alert(1)"></svg>')));
t('too big refused', throws(fn() => Media::storeImage('icon', str_repeat('a', Media::MAX_BYTES + 1))));
$url = Media::storeImage('icon', $withExif);
t('local storage', preg_match('#^https://fed\.lifeofpablo\.test/media/icon-[0-9a-f]{20}\.jpg$#', $url) === 1 && !str_contains(file_get_contents(Media::localDir() . '/' . basename($url)), 'GPSDATA'));
putenv('FED_MEDIA_STORAGE=b2');
t('b2 without settings refused', throws(fn() => Media::storeImage('icon', $jpeg)));
putenv('FED_B2_KEY_ID=kid'); putenv('FED_B2_APP_KEY=secret'); putenv('FED_B2_BUCKET_ID=bucket'); putenv('FED_MEDIA_URL=https://static.lifeofpablo.test'); putenv('FED_B2_PREFIX=media/fed');
$b2 = [];
Media::$b2Http = function ($method, $url, $headers, $body) use (&$b2) {
    $b2[] = [$method, $url, $headers];
    if (str_ends_with($url, 'b2_authorize_account')) return [200, json_encode(['apiUrl' => 'https://api001.b2.test', 'authorizationToken' => 'acct'])];
    if (str_ends_with($url, 'b2_get_upload_url')) return [200, json_encode(['uploadUrl' => 'https://pod.b2.test/up', 'authorizationToken' => 'up'])];
    return [200, '{}'];
};
$url = Media::storeImage('header', $png);
t('b2 upload', preg_match('#^https://static\.lifeofpablo\.test/media/fed/header-[0-9a-f]{20}\.png$#', $url) === 1 && count($b2) === 3 && in_array('X-Bz-File-Name: media/fed/' . basename($url), $b2[2][2], true));
foreach (['FED_MEDIA_STORAGE', 'FED_B2_KEY_ID', 'FED_B2_APP_KEY', 'FED_B2_BUCKET_ID', 'FED_MEDIA_URL', 'FED_B2_PREFIX'] as $k) putenv($k);
Media::$b2Http = null;
$store->set('icon_url', 'https://static.example/icon.jpg');
t('uploaded avatar used in profile', Actor::document($store)['icon']['url'] === 'https://static.example/icon.jpg');


// ---- Publishing the website's posts ------------------------------------------------------------
$rss = function (array $items): string {
    $x = '<?xml version="1.0" encoding="utf-8"?><rss version="2.0" xmlns:content="http://purl.org/rss/1.0/modules/content/"><channel><title>t</title>';
    foreach ($items as $i) {
        $x .= '<item><title>' . htmlspecialchars($i['title'] ?? '') . '</title><link>' . $i['url'] . '</link><pubDate>' . date(DATE_RSS, $i['at']) . '</pubDate>'
            . '<content:encoded><![CDATA[' . $i['html'] . ']]></content:encoded></item>';
    }
    return $x . '</channel></rss>';
};
$site = 'https://lifeofpablo.test';
$feedItems = ['main' => [], 'notes' => []];
putenv("FED_FEEDS=$site/feed.xml $site/notes.xml");
Publisher::$fetch = function (string $url) use (&$feedItems, $rss, $site) {
    return ['status' => 200, 'body' => $rss($url === "$site/feed.xml" ? $feedItems['main'] : $feedItems['notes']), 'headers' => [], 'url' => $url];
};
$fediPost = 'https://masto.example/@zoe/111';
$zoe = 'https://masto.example/users/zoe';
$zoePriv = $makeRemote($zoe);
$remoteActors[$fediPost] = ['id' => 'https://masto.example/users/zoe/statuses/111', 'type' => 'Note', 'attributedTo' => $zoe, 'content' => 'hi'];
$posted = [];
$fakeRemote = function (string $method, string $url, array $headers, ?string $body) use (&$remoteActors, &$posted) {
    if ($method === 'POST') { $posted[] = ['url' => $url, 'body' => $body]; return ['status' => 202, 'headers' => [], 'body' => '', 'url' => $url]; }
    $doc = $remoteActors[$url] ?? null;
    if ($doc === 'gone') return ['status' => 410, 'headers' => [], 'body' => '', 'url' => $url];
    return $doc === null ? ['status' => 404, 'headers' => [], 'body' => '<html>', 'url' => $url] : ['status' => 200, 'headers' => [], 'body' => json_encode($doc), 'url' => $url];
};
Remote::$http = $fakeRemote;
$store->addFollower('https://zed.example/users/zed', 'https://zed.example/users/zed/inbox', 'https://zed.example/inbox', 'https://zed.example/f/1');
$pending = fn() => array_map(fn($r) => [$r['inbox'], json_decode($r['body'], true)], $store->dueDeliveries(100));
$clearQueue = fn() => (new PDO('sqlite:' . Config::dbPath()))->exec("UPDATE outgoing SET status = 'sent' WHERE status = 'pending'");
$clearQueue();

$now = time();
$feedItems['main'] = [['url' => "$site/blog/older-post", 'title' => 'Older post', 'at' => $now - 3600, 'html' => '<p>Old news</p>']];
$feedItems['notes'] = [['url' => "$site/notes/earlier", 'at' => $now - 7200, 'html' => '<p>Earlier note</p>']];
$working = Publisher::$fetch;
Publisher::$fetch = fn($url) => $url === "$site/notes.xml" ? null : $working($url);
$sum = Publisher::poll($store);
t('snapshot not finished while a feed is unreachable', $sum['baseline'] === 1 && $store->get('baseline_done') === null);
Publisher::$fetch = $working;
$sum = Publisher::poll($store);
t('first full poll finishes the snapshot', $sum['baseline'] === 1 && $sum['sent'] === 0 && $pending() === [] && $store->get('baseline_done') !== null);
t('snapshot posts are in the outbox', Outbox::page($store, 0)['totalItems'] === 2 && count(Outbox::page($store, 1)['orderedItems']) === 2);
t('poll not due right after', !Publisher::due($store));

$feedItems['notes'][] = ['url' => "$site/notes/lunch", 'at' => $now - 60, 'html' =>
    '<p class="note-context">Checked in at <span class="p-checkin h-card"><a class="u-url" href="https://foursquare.com/v/1"><span class="p-name">Bada</span></a>, <span class="p-locality">Khlong Toei</span><data class="p-latitude" value="13.72"></data><data class="p-longitude" value="100.57"></data></span></p>'
    . '<div class="note-map"><img src="/media/map.png"></div><p style="color:red" onclick="x()">So good. <a href="/notes/">More notes</a></p><img class="u-photo" src="https://cdn.example/a.jpg" alt="noodles"><img src="/media/b.png" alt=""><style>p{}</style><script>alert(1)</script>'];
$feedItems['main'][] = ['url' => "$site/blog/big-news", 'title' => 'Big news', 'at' => $now - 50, 'html' => '<p>Long <strong>article</strong> body.</p><img src="/media/c.jpg" alt="c">'];
$feedItems['notes'][] = ['url' => "$site/notes/reply-to-zoe", 'at' => $now - 40, 'html' => '<p class="note-context">Replying to <a class="u-in-reply-to" href="' . $fediPost . '">' . $fediPost . '</a></p><p>Agreed!</p>'];
$feedItems['notes'][] = ['url' => "$site/notes/like-zoe", 'at' => $now - 30, 'html' => '<p class="note-context">Liked <a class="u-like-of" href="' . $fediPost . '">' . $fediPost . '</a></p>'];
$feedItems['notes'][] = ['url' => "$site/notes/repost-web", 'at' => $now - 20, 'html' => '<p class="note-context">Reposted <a class="u-repost-of" href="https://blog.example/post">https://blog.example/post</a></p><p>Worth reading.</p>'];
$feedItems['notes'][] = ['url' => "$site/notes/found-late", 'at' => $now - 86400 * 5, 'html' => '<p>From last week</p>'];
$store->set('poll_now', '1');
t('check now makes a poll due', Publisher::due($store));
$sum = Publisher::poll($store);
t('new posts sent, late one not', $sum['sent'] === 5 && $sum['baseline'] === 1);
$q = $pending();
$byObject = [];
foreach ($q as [$inbox, $act]) { $key = is_array($act['object']) ? $act['object']['url'] ?? $act['object']['id'] : $act['id']; $byObject[$key][] = [$inbox, $act]; }

$lunch = $byObject["$site/notes/lunch"][0][1] ?? null;
t('note sent as Create Note to followers', $lunch && $lunch['type'] === 'Create' && $lunch['object']['type'] === 'Note' && $byObject["$site/notes/lunch"][0][0] === 'https://zed.example/inbox');
$c = $lunch['object']['content'] ?? '';
t('check-in keeps venue, loses coordinates and map', str_contains($c, 'Bada') && str_contains($c, 'Khlong Toei') && !str_contains($c, '13.72') && !str_contains($c, 'map.png'));
t('scripts, styles and handlers removed', !str_contains($c, 'alert') && !str_contains($c, 'p{}') && !str_contains($c, 'onclick') && !str_contains($c, 'color:red'));
t('relative links made absolute', str_contains($c, 'href="https://lifeofpablo.test/notes/"'));
t('images become attachments', array_column($lunch['object']['attachment'] ?? [], 'url') === ['https://cdn.example/a.jpg', 'https://lifeofpablo.test/media/b.png'] && $lunch['object']['attachment'][0]['name'] === 'noodles' && !str_contains($c, '<img'));
t('object points at the permalink', $lunch['object']['url'] === "$site/notes/lunch" && $lunch['object']['id'] === Actor::id() . '/posts/' . Posts::idFor("$site/notes/lunch"));
t('public and to followers', $lunch['object']['to'] === [Activities::PUBLIC] && $lunch['object']['cc'] === [Actor::id() . '/followers']);

$article = $byObject["$site/blog/big-news"][0][1]['object'] ?? null;
t('blog post sent as Article with title', $article && $article['type'] === 'Article' && $article['name'] === 'Big news' && !isset($article['attachment']));

$reply = $byObject["$site/notes/reply-to-zoe"] ?? [];
$replyInboxes = array_column($reply, 0);
sort($replyInboxes);
$r1 = $reply[0][1]['object'] ?? [];
t('reply threads onto the fediverse post', ($r1['inReplyTo'] ?? null) === 'https://masto.example/users/zoe/statuses/111');
t('reply mentions and reaches the author', in_array($zoe, $r1['cc'] ?? [], true) && ($r1['tag'][0]['href'] ?? null) === $zoe && ($r1['tag'][0]['name'] ?? null) === '@zoe@masto.example' && $replyInboxes === ["$zoe/inbox", 'https://zed.example/inbox']);
t('reply drops the "Replying to" line', !str_contains($r1['content'] ?? '', 'Replying to') && str_contains($r1['content'] ?? '', 'Agreed!'));

$likes = array_values(array_filter($q, fn($x) => $x[1]['type'] === 'Like'));
t('like sent as Like, only to the author', count($likes) === 1 && $likes[0][0] === "$zoe/inbox" && $likes[0][1]['object'] === 'https://masto.example/users/zoe/statuses/111');
$web = $byObject["$site/notes/repost-web"][0][1]['object'] ?? [];
t('repost of a non-fediverse page stays a note with its context', ($web['type'] ?? '') === 'Note' && str_contains($web['content'] ?? '', 'Reposted') && !isset($web['inReplyTo']));
t('late post kept as snapshot', $store->postByUrl("$site/notes/found-late")['status'] === 'baseline');
t('outbox counts public posts, not likes', Outbox::page($store, 0)['totalItems'] === 7);

// Edits
$clearQueue();
Publisher::poll($store);
t('unchanged poll sends nothing', $pending() === []);
$feedItems['main'][1]['html'] = '<p>Long <strong>article</strong> body, now corrected.</p>';
$feedItems['notes'][2]['html'] = str_replace('Agreed!', 'Agreed, strongly!', $feedItems['notes'][2]['html']);
$sum = Publisher::poll($store);
$q = $pending();
$updates = array_values(array_filter($q, fn($x) => $x[1]['type'] === 'Update'));
t('edits send Updates', $sum['updated'] === 2 && count($updates) === 3);
$replyUpdate = array_values(array_filter($updates, fn($x) => ($x[1]['object']['inReplyTo'] ?? null) !== null));
t('edited reply keeps its thread and author', count($replyUpdate) === 2 && isset($replyUpdate[0][1]['object']['updated']) && str_contains($replyUpdate[0][1]['object']['content'], 'strongly'));

// Check-ins can be switched off
$clearQueue();
putenv('FED_CHECKINS=skip');
$feedItems['notes'][] = ['url' => "$site/notes/checkin-2", 'at' => $now - 10, 'html' => '<p class="note-context">Checked in at <span class="p-checkin h-card"><span class="p-name">Cafe</span></span></p>'];
Publisher::poll($store);
t('check-ins skipped when switched off', $store->postByUrl("$site/notes/checkin-2")['status'] === 'skipped' && $pending() === []);
putenv('FED_CHECKINS');

// Taking a post back
$clearQueue();
$lunchId = Posts::idFor("$site/notes/lunch");
Publisher::remove($lunchId, $store);
$q = $pending();
t('take back sends Delete', count($q) === 1 && $q[0][1]['type'] === 'Delete' && $q[0][1]['object']['id'] === Actor::id() . "/posts/$lunchId");
$clearQueue();
Publisher::remove(Posts::idFor("$site/notes/like-zoe"), $store);
$q = $pending();
t('take back a like sends Undo to the author', count($q) === 1 && $q[0][0] === "$zoe/inbox" && $q[0][1]['type'] === 'Undo' && $q[0][1]['object']['type'] === 'Like');
$clearQueue();
$feedItems['notes'][1]['html'] .= '<p>edited after taking back</p>';
Publisher::poll($store);
t('taken-back post not resent on edit', $pending() === []);

// Resolving
t('own site never resolved', Publisher::resolve("$site/notes/x", $store) === null);
$remoteActors['https://masto.example/@liar/1'] = ['id' => 'https://evil.example/statuses/1', 'type' => 'Note', 'attributedTo' => 'https://evil.example/users/x'];
t('post vouched for by another server ignored', Publisher::resolve('https://masto.example/@liar/1', $store) === null);
$feedFail = Publisher::$fetch;
Publisher::$fetch = fn($url) => null;
$before = $store->get('baseline_done');
Publisher::poll($store);
t('unreachable site reported, nothing changed', str_contains((string) $store->get('last_poll_error'), 'could not be reached') && $store->get('baseline_done') === $before);
Publisher::$fetch = $feedFail;
Publisher::$fetch = null;
Remote::$http = null;
putenv('FED_FEEDS');


// ---- Responses: replies, likes and boosts of the site's posts --------------------------------------
Remote::$http = $fakeRemote;
$store->set('last_poll', (string) time()); // keep the worker from polling feeds here
$remoteActors[$zoe]['icon'] = ['type' => 'Image', 'url' => 'https://masto.example/avatars/zoe.png'];
(new PDO('sqlite:' . Config::dbPath()))->exec("UPDATE actors SET fetched_at = 0 WHERE id = '$zoe'");
$news = Posts::idFor("$site/blog/big-news");
$newsId = Actor::id() . "/posts/$news";
$state = function (string $activityId) use ($status) { return $status($activityId)['status'] ?? null; };
$api = fn() => Interactions::forTarget("$site/blog/big-news", $store);

t('text drops the leading mention of you', Interactions::text('<p><span class="h-card"><a href="https://lifeofpablo.test/ap/pablo" class="u-url mention">@<span>pablo</span></a></span> Hello &amp; welcome<br>line2</p><p>para</p>') === "Hello & welcome\nline2\n\npara");
t('text keeps other mentions', str_starts_with(Interactions::text('<p>@sam hi</p>'), '@sam'));

$zoeNote = fn(string $n, array $extra = []) => $extra + ['id' => "https://masto.example/users/zoe/statuses/r$n", 'type' => 'Note', 'attributedTo' => $zoe, 'url' => "https://masto.example/@zoe/r$n",
    'content' => "<p>@pablo Reply $n</p>", 'inReplyTo' => $newsId, 'published' => gmdate('Y-m-d\TH:i:s\Z'), 'to' => [Activities::PUBLIC], 'cc' => [$zoe . '/followers', Actor::id()]];
$send(['id' => 'https://masto.example/c/1', 'type' => 'Create', 'actor' => $zoe, 'object' => $zoeNote('1')], $zoePriv, '/ap/inbox');
Worker::tick($store);
$out = $api();
t('reply to a post is shown', $state('https://masto.example/c/1') === 'done' && count($out['replies']) === 1 && $out['replies'][0]['content'] === 'Reply 1');
t('reply has its author', $out['replies'][0]['author']['handle'] === '@zoe@masto.example' && $out['replies'][0]['url'] === 'https://masto.example/@zoe/r1');
t('without copies, the avatar is linked where it is', $out['replies'][0]['author']['photo'] === 'https://masto.example/avatars/zoe.png');
$send(['id' => 'https://masto.example/c/2', 'type' => 'Create', 'actor' => $zoe, 'object' => $zoeNote('2', ['inReplyTo' => "$site/blog/big-news"])], $zoePriv, '/ap/inbox');
Worker::tick($store);
t('reply naming the permalink also counts', count($api()['replies']) === 2);

$send(['id' => 'https://masto.example/like/1', 'type' => 'Like', 'actor' => $zoe, 'object' => $newsId], $zoePriv, '/ap/inbox');
$send(['id' => 'https://masto.example/boost/1', 'type' => 'Announce', 'actor' => $zoe, 'object' => $newsId, 'to' => [Activities::PUBLIC]], $zoePriv, '/ap/inbox');
Worker::tick($store);
t('likes and boosts shown', count($api()['likes']) === 1 && count($api()['reposts']) === 1);
$send(['id' => 'https://masto.example/undo/like1', 'type' => 'Undo', 'actor' => $zoe, 'object' => 'https://masto.example/like/1'], $zoePriv, '/ap/inbox');
$send(['id' => 'https://masto.example/undo/boost1', 'type' => 'Undo', 'actor' => $zoe, 'object' => ['id' => 'https://masto.example/boost/other-id', 'type' => 'Announce', 'actor' => $zoe, 'object' => $newsId]], $zoePriv, '/ap/inbox');
Worker::tick($store);
t('undo like by id, undo boost by its object', count($api()['likes']) === 0 && count($api()['reposts']) === 0);

$send(['id' => 'https://masto.example/u/1', 'type' => 'Update', 'actor' => $zoe, 'object' => $zoeNote('1', ['content' => '<p>@pablo Reply 1, edited</p>'])], $zoePriv, '/ap/inbox');
Worker::tick($store);
t('edited reply updated', $api()['replies'][0]['content'] === 'Reply 1, edited');
$send(['id' => 'https://bob.example/u/1', 'type' => 'Update', 'actor' => $bob, 'object' => $zoeNote('1', ['attributedTo' => $bob, 'content' => 'hijacked'])], $bobPriv, '/ap/inbox');
$send(['id' => 'https://bob.example/d/1', 'type' => 'Delete', 'actor' => $bob, 'object' => 'https://masto.example/users/zoe/statuses/r1'], $bobPriv, '/ap/inbox');
Worker::tick($store);
t('others cannot edit or delete it', $api()['replies'][0]['content'] === 'Reply 1, edited' && count($api()['replies']) === 2);
$send(['id' => 'https://masto.example/d/2', 'type' => 'Delete', 'actor' => $zoe, 'object' => ['id' => 'https://masto.example/users/zoe/statuses/r2', 'type' => 'Tombstone']], $zoePriv, '/ap/inbox');
Worker::tick($store);
t('deleted reply removed', count($api()['replies']) === 1);

$send(['id' => 'https://bob.example/c/forged', 'type' => 'Create', 'actor' => $bob, 'object' => $zoeNote('9', ['id' => 'https://bob.example/n/9'])], $bobPriv, '/ap/inbox');
Worker::tick($store);
t('post attributed to someone else refused', $state('https://bob.example/c/forged') === 'failed' && count($api()['replies']) === 1);
$send(['id' => 'https://masto.example/c/dm', 'type' => 'Create', 'actor' => $zoe, 'object' => $zoeNote('dm', ['to' => [Actor::id()], 'cc' => [], 'tag' => [['type' => 'Mention', 'href' => Actor::id()]]])], $zoePriv, '/ap/inbox');
Worker::tick($store);
$dm = $store->interaction('https://masto.example/users/zoe/statuses/rdm');
t('private reply never shown', $dm['status'] === 'private' && count($api()['replies']) === 1);
$store->setInteractionStatus((int) $dm['id'], 'visible');
t('private reply cannot be switched on', $store->interaction('https://masto.example/users/zoe/statuses/rdm')['status'] === 'private');
$send(['id' => 'https://masto.example/c/m', 'type' => 'Create', 'actor' => $zoe, 'object' => $zoeNote('m', ['inReplyTo' => 'https://elsewhere.example/x', 'tag' => [['type' => 'Mention', 'href' => Actor::id()]]])], $zoePriv, '/ap/inbox');
$send(['id' => 'https://masto.example/c/x', 'type' => 'Create', 'actor' => $zoe, 'object' => $zoeNote('x', ['inReplyTo' => 'https://elsewhere.example/x'])], $zoePriv, '/ap/inbox');
Worker::tick($store);
t('mention kept for the admin, not the post', $store->interaction('https://masto.example/users/zoe/statuses/rm')['kind'] === 'mention' && count($api()['replies']) === 1);
t('unrelated post ignored', $state('https://masto.example/c/x') === 'ignored');
t('like of something else ignored', (function () use ($send, $zoe, $zoePriv, $state) {
    $send(['id' => 'https://masto.example/like/x', 'type' => 'Like', 'actor' => $zoe, 'object' => 'https://elsewhere.example/x'], $zoePriv, '/ap/inbox');
    Worker::tick(Store::open());
    return $state('https://masto.example/like/x') === 'ignored';
})());

putenv('FED_INTERACTIONS=review');
$send(['id' => 'https://masto.example/c/3', 'type' => 'Create', 'actor' => $zoe, 'object' => $zoeNote('3')], $zoePriv, '/ap/inbox');
Worker::tick($store);
$held = $store->interaction('https://masto.example/users/zoe/statuses/r3');
t('review mode holds replies', $held['status'] === 'pending' && count($api()['replies']) === 1);
$store->setInteractionStatus((int) $held['id'], 'visible');
t('approved reply shown', count($api()['replies']) === 2);
putenv('FED_INTERACTIONS');

// A deleted account takes its responses with it
$send(['id' => 'https://bob.example/like/n', 'type' => 'Like', 'actor' => $bob, 'object' => $newsId], $bobPriv, '/ap/inbox');
Worker::tick($store);
t('bob likes it', count($api()['likes']) === 1);
$remoteActors[$bob] = 'gone';
(new PDO('sqlite:' . Config::dbPath()))->exec("UPDATE actors SET fetched_at = 0 WHERE id = '$bob'");
$send(['id' => 'https://bob.example/del', 'type' => 'Delete', 'actor' => $bob, 'object' => $bob], $bobPriv, '/ap/inbox');
Worker::tick($store);
t('deleted account responses removed', count($api()['likes']) === 0);

// Avatar copies
$img = imagecreatetruecolor(4, 4);
ob_start(); imagepng($img); $avatarPng = ob_get_clean();
$fetched = [];
Avatars::$fetch = function ($url) use (&$fetched, $avatarPng) { $fetched[] = $url; return ['status' => 200, 'body' => $avatarPng, 'headers' => [], 'url' => $url]; };
putenv('FED_CACHE_AVATARS=true');
Avatars::ensure($zoe, $store);
$photo = $api()['replies'][0]['author']['photo'];
t('avatar copied', preg_match('#^https://fed\.lifeofpablo\.test/media/avatar-[0-9a-f]{20}\.png$#', $photo) === 1 && is_file(Media::localDir() . '/' . basename($photo)));
Avatars::ensure($zoe, $store);
t('copied once', count($fetched) === 1);
(new PDO('sqlite:' . Config::dbPath()))->exec("UPDATE actors SET icon = 'https://masto.example/avatars/zoe-new.png' WHERE id = '$zoe'");
Avatars::ensure($zoe, $store);
t('changed avatar copied again', count($fetched) === 2 && end($fetched) === 'https://masto.example/avatars/zoe-new.png');
Avatars::$fetch = fn($url) => ['status' => 200, 'body' => '<svg/>', 'headers' => [], 'url' => $url];
(new PDO('sqlite:' . Config::dbPath()))->exec("UPDATE actors SET icon = 'https://masto.example/avatars/evil.svg' WHERE id = '$zoe'");
Avatars::ensure($zoe, $store);
t('non-images not copied', $store->actor($zoe)['icon_source'] === 'https://masto.example/avatars/zoe-new.png');
putenv('FED_CACHE_AVATARS');
Avatars::$fetch = null;
t('unknown post has no responses', Interactions::forTarget("$site/notes/never", $store) === null);
Remote::$http = null;

// ---- Over HTTP -------------------------------------------------------------------------------
if (!function_exists('proc_open') || !function_exists('curl_init')) {
    echo "Skipping HTTP tests (needs proc_open and curl)\n";
} else {
    $port = random_int(20000, 40000);
    $idpPort = $port + 1;
    $idp = "http://127.0.0.1:$idpPort";
    $app = "http://127.0.0.1:$port";
    $k = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($k, $kp);
    file_put_contents("$dir/key.pem", $kp);
    $serverEnv = array_merge($env, [
        'FED_DB_PATH' => "$dir/http.sqlite",
        'FED_SESSION_PATH' => "$dir/sessions",
        'FED_APP_URL' => "$app/",
        'FED_PROXY_SECRET' => 'proxy-secret',
        'FED_ALLOW_PRIVATE' => 'true',
        'FED_ADMIN_PASSWORD_HASH' => password_hash('correct horse battery', PASSWORD_BCRYPT),
        'FED_ADMIN_ME' => "$idp/me",
        'FED_OIDC_ISSUER' => $idp,
        'FED_OIDC_CLIENT_ID' => 'fed-test',
        'FED_OIDC_ALLOWED_EMAILS' => 'pablo@example.com',
        'FAKE_DIR' => $dir,
        'PATH' => getenv('PATH'),
    ]);
    $spawn = fn($p, $router) => proc_open([PHP_BINARY, '-S', "127.0.0.1:$p", $router], [0 => ['pipe', 'r'], 1 => ['file', "$dir/server-$p.log", 'a'], 2 => ['file', "$dir/server-$p.log", 'a']], $pipes, __DIR__ . '/..', $serverEnv);
    $servers = [$spawn($port, __DIR__ . '/router.php'), $spawn($idpPort, __DIR__ . '/fake-idp.php')];
    foreach ([$port, $idpPort] as $p) {
        for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $p); $i++) usleep(100000);
    }
    $jar = "$dir/cookies";
    $http = function (string $method, string $url, array $headers = [], ?string $body = null, bool $cookies = false) use ($jar): array {
        $c = curl_init($url);
        $got = [];
        curl_setopt_array($c, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => 10,
            CURLOPT_HEADERFUNCTION => function ($c, $line) use (&$got) { if (str_contains($line, ':')) { [$k, $v] = explode(':', $line, 2); $got[strtolower(trim($k))] = trim($v); } return strlen($line); }]);
        if ($body !== null) curl_setopt($c, CURLOPT_POSTFIELDS, $body);
        if ($cookies) { curl_setopt($c, CURLOPT_COOKIEJAR, $jar); curl_setopt($c, CURLOPT_COOKIEFILE, $jar); }
        $out = (string) curl_exec($c);
        return ['status' => curl_getinfo($c, CURLINFO_HTTP_CODE), 'headers' => $got, 'body' => $out];
    };
    $site = ['Host: lifeofpablo.test', 'X-Pabs-Fed-Proxy: proxy-secret'];
    $ap = ['Accept: application/activity+json'];

    $r = $http('GET', "$app/.well-known/webfinger?resource=" . rawurlencode('acct:pablo@lifeofpablo.test'), $site);
    t('http webfinger', $r['status'] === 200 && str_starts_with($r['headers']['content-type'] ?? '', 'application/jrd+json') && json_decode($r['body'], true)['subject'] === 'acct:pablo@lifeofpablo.test');
    t('http webfinger cors', ($r['headers']['access-control-allow-origin'] ?? '') === '*');
    t('http webfinger unknown', $http('GET', "$app/.well-known/webfinger?resource=acct:nobody@lifeofpablo.test", $site)['status'] === 404);
    $r = $http('GET', "$app/ap/pablo", array_merge($site, $ap));
    $doc = json_decode($r['body'], true);
    t('http actor', $r['status'] === 200 && str_starts_with($r['headers']['content-type'] ?? '', 'application/activity+json') && $doc['id'] === 'https://lifeofpablo.test/ap/pablo');
    $r = $http('GET', "$app/ap/pablo", array_merge($site, ['Accept: text/html']));
    t('http actor sends browsers to the website', $r['status'] === 302 && $r['headers']['location'] === 'https://lifeofpablo.test/');
    t('http outbox', json_decode($http('GET', "$app/ap/pablo/outbox", array_merge($site, $ap))['body'], true)['totalItems'] === 0);
    t('http followers', json_decode($http('GET', "$app/ap/pablo/followers", array_merge($site, $ap))['body'], true)['type'] === 'OrderedCollection');
    t('http nodeinfo', json_decode($http('GET', "$app/ap/nodeinfo/2.1", $site)['body'], true)['version'] === '2.1');
    t('http host-meta', str_contains($http('GET', "$app/.well-known/host-meta", $site)['body'], 'lrdd'));
    t('http inbox GET refused', $http('GET', "$app/ap/inbox", $site)['status'] === 405);
    $fbody = json_encode(['id' => 'https://remote.example/f/2', 'type' => 'Follow', 'actor' => 'https://remote.example/users/a', 'object' => 'https://lifeofpablo.test/ap/pablo']);
    $lines = HttpSignature::sign('POST', 'https://lifeofpablo.test/ap/pablo/inbox', $fbody, 'https://remote.example/users/a#main-key', $remotePriv);
    $lines = array_filter($lines, fn($l) => !str_starts_with($l, 'Host:'));
    $r = $http('POST', "$app/ap/pablo/inbox", array_merge($site, $lines, ['Content-Type: application/activity+json']), $fbody);
    t('http inbox queues a follow', $r['status'] === 202);
    t('http inbox unsigned', $http('POST', "$app/ap/inbox", array_merge($site, ['Content-Type: application/activity+json']), $fbody)['status'] === 401);

    // Direct requests and bad secrets
    t('direct public path refused', $http('GET', "$app/ap/pablo", array_merge(['Host: fed.lifeofpablo.test'], $ap))['status'] === 421);
    t('wrong secret refused', $http('GET', "$app/ap/pablo", array_merge(['Host: lifeofpablo.test', 'X-Pabs-Fed-Proxy: nope'], $ap))['status'] === 421);
    t('admin unreachable through the proxy', $http('GET', "$app/admin", $site)['status'] === 404);

    // Gone
    $r = $http('GET', "$app/users/pablo", ['Host: social.lifeofpablo.test', 'Accept: application/activity+json']);
    $doc = json_decode($r['body'], true);
    t('old mastodon actor is gone', $r['status'] === 410 && $doc['type'] === 'Tombstone' && $doc['id'] === 'https://social.lifeofpablo.test/users/pablo');
    t('old webfinger is gone', $http('GET', "$app/.well-known/webfinger?resource=acct:pablo@lifeofpablo.test", ['Host: social.lifeofpablo.test'])['status'] === 410);
    $r = $http('GET', "$app/@pablo/123", ['Host: social.lifeofpablo.test', 'Accept: text/html']);
    t('old page explains where to go', $r['status'] === 410 && str_contains($r['body'], '@pablo@lifeofpablo.test'));

    // Admin: password
    $csrf = function () use ($http, $app) {
        preg_match('/name="_csrf" value="([^"]+)"/', $http('GET', "$app/admin", [], null, true)['body'], $m);
        return $m[1] ?? '';
    };
    $page = $http('GET', "$app/admin", [], null, true)['body'];
    t('sign-in page offers all three', str_contains($page, '/admin/oidc') && str_contains($page, '/admin/indieauth') && str_contains($page, 'type="password"'));
    t('home is an h-app with redirect_uri', str_contains($http('GET', "$app/")['body'], 'rel="redirect_uri" href="' . $app . '/admin/indieauth/callback"'));
    t('no csrf refused', $http('POST', "$app/admin/password", [], 'password=correct+horse+battery', true)['status'] === 400);
    t('wrong password refused', $http('POST', "$app/admin/password", [], http_build_query(['_csrf' => $csrf(), 'password' => 'nope']), true)['status'] === 400);
    $r = $http('POST', "$app/admin/password", [], http_build_query(['_csrf' => $csrf(), 'password' => 'correct horse battery']), true);
    t('right password signs in', $r['status'] === 303 && str_contains($http('GET', "$app/admin", [], null, true)['body'], 'Signed in as password'));
    $dash = $http('GET', "$app/admin", [], null, true)['body'];
    t('dashboard shows the queued follow', str_contains($dash, 'https://remote.example/users/a') && str_contains($dash, 'Follow'));
    $http('POST', "$app/admin/logout", [], http_build_query(['_csrf' => $csrf()]), true);
    t('signed out', str_contains($http('GET', "$app/admin", [], null, true)['body'], 'Sign in</h1>'));

    // Admin: OIDC, the whole round trip against the fake provider
    $signInWith = function (string $method, array $who) use ($http, $app, $csrf, $dir) {
        file_put_contents("$dir/who.json", json_encode($who));
        $r = $http('POST', "$app/admin/$method", [], http_build_query(['_csrf' => $csrf()]), true);
        if ($r['status'] !== 303) return $r;
        $r = $http('GET', $r['headers']['location']);
        if ($r['status'] !== 302) return $r;
        return $http('GET', $r['headers']['location'], [], null, true);
    };
    $r = $signInWith('oidc', ['email' => 'pablo@example.com']);
    t('oidc signs in', $r['status'] === 303 && str_contains($http('GET', "$app/admin", [], null, true)['body'], 'Signed in as pablo@example.com (oidc)'));
    $http('POST', "$app/admin/logout", [], http_build_query(['_csrf' => $csrf()]), true);
    $r = $signInWith('oidc', ['email' => 'stranger@example.com']);
    t('oidc stranger refused', $r['status'] === 400 && str_contains($r['body'], 'not allowed'));
    $r = $signInWith('oidc', ['email' => 'pablo@example.com', 'aud' => 'someone-else']);
    t('oidc token for another client refused', $r['status'] === 400);

    // Admin: IndieAuth
    $r = $signInWith('indieauth', ['me' => "$idp/me"]);
    t('indieauth signs in', $r['status'] === 303 && str_contains($http('GET', "$app/admin", [], null, true)['body'], '(indieauth)'));
    $http('POST', "$app/admin/logout", [], http_build_query(['_csrf' => $csrf()]), true);
    $r = $signInWith('indieauth', ['me' => 'http://127.0.0.1:1/someone-else']);
    t('indieauth other website refused', $r['status'] === 400);
    t('callback without a started sign-in refused', $http('GET', "$app/admin/oidc/callback?code=x&state=y", [], null, true)['status'] === 400);



    // Posts over HTTP: objects, permalinks through the proxy, taken-back posts
    $hs = new Store("$dir/http.sqlite");
    Publisher::$fetch = fn($url) => ['status' => 200, 'body' => $rss([['url' => 'https://lifeofpablo.test/notes/hello', 'at' => time() - 3600, 'html' => '<p>Hello fediverse</p>']]), 'headers' => [], 'url' => $url];
    putenv('FED_FEEDS=https://lifeofpablo.test/feed.xml');
    Publisher::poll($hs);
    $pid = Posts::idFor('https://lifeofpablo.test/notes/hello');
    $r = $http('GET', "$app/ap/pablo/posts/$pid", array_merge($site, $ap));
    $doc = json_decode($r['body'], true);
    t('post served as a Note', $r['status'] === 200 && $doc['type'] === 'Note' && str_contains($doc['content'], 'Hello fediverse') && is_array($doc['@context']));
    t('post in a browser goes to the permalink', $http('GET', "$app/ap/pablo/posts/$pid", array_merge($site, ['Accept: text/html']))['headers']['location'] === 'https://lifeofpablo.test/notes/hello');
    t('post activity served', json_decode($http('GET', "$app/ap/pablo/posts/$pid/activity", array_merge($site, $ap))['body'], true)['type'] === 'Create');
    $r = $http('GET', "$app/notes/hello", array_merge($site, $ap));
    t('permalink asked for as ActivityPub gets the Note', $r['status'] === 200 && json_decode($r['body'], true)['id'] === "https://lifeofpablo.test/ap/pablo/posts/$pid");
    t('home page asked for as ActivityPub gets the account', json_decode($http('GET', "$app/", array_merge($site, $ap))['body'], true)['type'] === 'Person');
    t('unknown permalink 404', $http('GET', "$app/notes/nope", array_merge($site, $ap))['status'] === 404);
    t('permalink as html through the proxy still refused', $http('GET', "$app/notes/hello", array_merge($site, ['Accept: text/html']))['status'] === 404);
    $out = json_decode($http('GET', "$app/ap/pablo/outbox", array_merge($site, $ap))['body'], true);
    $page = json_decode($http('GET', "$app/ap/pablo/outbox?page=1", array_merge($site, $ap))['body'], true);
    t('outbox pages', $out['totalItems'] === 1 && $out['first'] === 'https://lifeofpablo.test/ap/pablo/outbox?page=1' && $page['orderedItems'][0]['object']['id'] === "https://lifeofpablo.test/ap/pablo/posts/$pid");
    Publisher::remove($pid, $hs);
    $r = $http('GET', "$app/ap/pablo/posts/$pid", array_merge($site, $ap));
    t('taken-back post is 410 Tombstone', $r['status'] === 410 && json_decode($r['body'], true)['type'] === 'Tombstone');
    Publisher::$fetch = null;
    putenv('FED_FEEDS');


    // Responses API and moderation
    $hs2 = new Store("$dir/http.sqlite");
    $hs2->savePost(Posts::idFor('https://lifeofpablo.test/notes/hi'), 'https://lifeofpablo.test/notes/hi', 'Note', ['id' => 'x'], 'h', time(), 'sent');
    $hs2->saveActor(['id' => 'https://m.example/users/a', 'inbox' => 'https://m.example/users/a/inbox', 'shared_inbox' => null, 'key_id' => 'k', 'public_key' => null, 'name' => 'Ann <b>', 'handle' => '@a@m.example', 'url' => 'https://m.example/@a', 'icon' => null, 'doc' => '{}']);
    $hs2->saveInteraction('https://m.example/r/1', 'reply', Posts::idFor('https://lifeofpablo.test/notes/hi'), 'https://m.example/users/a', 'https://m.example/@a/1', 'Nice <script>', time(), 'visible');
    $r = $http('GET', "$app/api/interactions?target=" . rawurlencode('https://lifeofpablo.test/notes/hi'));
    $doc = json_decode($r['body'], true);
    t('api lists replies', $r['status'] === 200 && $doc['replies'][0]['content'] === 'Nice <script>' && $doc['replies'][0]['author']['name'] === 'Ann <b>' && ($r['headers']['access-control-allow-origin'] ?? '') === '*');
    t('api unknown post 404', $http('GET', "$app/api/interactions?target=https%3A%2F%2Flifeofpablo.test%2Fnope")['status'] === 404);
    t('api not reachable through the site proxy', $http('GET', "$app/api/interactions?target=x", $site)['status'] === 404);
    $http('POST', "$app/admin/password", [], http_build_query(['_csrf' => $csrf(), 'password' => 'correct horse battery']), true);
    $page = $http('GET', "$app/admin", [], null, true)['body'];
    t('admin lists responses, escaped', str_contains($page, 'Nice &lt;script&gt;') && str_contains($page, '@a@m.example') && !str_contains($page, 'Nice <script>'));
    $iid = $hs2->interaction('https://m.example/r/1')['id'];
    $http('POST', "$app/admin/interactions/status", [], http_build_query(['_csrf' => $csrf(), 'id' => $iid, 'status' => 'hidden']), true);
    t('hide removes it from the site', json_decode($http('GET', "$app/api/interactions?target=" . rawurlencode('https://lifeofpablo.test/notes/hi'))['body'], true)['replies'] === []);
    $http('POST', "$app/admin/logout", [], http_build_query(['_csrf' => $csrf()]), true);

    // Admin: profile image upload (local storage) and removing a follower
    $r = $http('POST', "$app/admin/password", [], http_build_query(['_csrf' => $csrf(), 'password' => 'correct horse battery']), true);
    $httpStore = new Store("$dir/http.sqlite");
    $httpStore->addFollower('https://dave.example/users/dave', 'https://dave.example/users/dave/inbox', 'https://dave.example/inbox', 'https://dave.example/f/1');
    $tmp = "$dir/upload.jpg";
    file_put_contents($tmp, $withExif);
    $c = curl_init("$app/admin/profile-image");
    curl_setopt_array($c, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEFILE => $jar, CURLOPT_COOKIEJAR => $jar,
        CURLOPT_POSTFIELDS => ['_csrf' => $csrf(), 'kind' => 'icon', 'image' => new CURLFile($tmp, 'image/jpeg', 'me.jpg')]]);
    curl_exec($c);
    t('upload redirects back', curl_getinfo($c, CURLINFO_HTTP_CODE) === 303);
    $page = $http('GET', "$app/admin", [], null, true)['body'];
    t('upload confirmed and followers told', str_contains($page, 'Avatar updated. Telling 1 follower server.'));
    $iconUrl = json_decode($http('GET', "$app/ap/pablo", array_merge($site, $ap))['body'], true)['icon']['url'] ?? '';
    t('profile shows the new avatar', str_starts_with($iconUrl, "$app/media/icon-"));
    $r = $http('GET', $iconUrl);
    t('avatar served without metadata', $r['status'] === 200 && ($r['headers']['content-type'] ?? '') === 'image/jpeg' && !str_contains($r['body'], 'GPSDATA'));
    t('media names checked', $http('GET', "$app/media/..%2Ffed.sqlite")['status'] === 404);
    t('update queued for the follower', $httpStore->recentDeliveries(1)[0]['type'] === 'Update' && $httpStore->recentDeliveries(1)[0]['inbox'] === 'https://dave.example/inbox');
    t('svg upload refused', (function () use ($app, $jar, $csrf, $dir) {
        file_put_contents("$dir/x.svg", '<svg xmlns="http://www.w3.org/2000/svg"/>');
        $c = curl_init("$app/admin/profile-image");
        curl_setopt_array($c, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEFILE => $jar, CURLOPT_COOKIEJAR => $jar,
            CURLOPT_POSTFIELDS => ['_csrf' => $csrf(), 'kind' => 'icon', 'image' => new CURLFile("$dir/x.svg", 'image/svg+xml', 'x.svg')]]);
        curl_exec($c);
        return true;
    })() && str_contains($http('GET', "$app/admin", [], null, true)['body'], 'Use a JPEG, PNG or GIF image.'));
    $page = $http('GET', "$app/admin", [], null, true)['body'];
    t('followers listed', str_contains($page, 'https://dave.example/users/dave'));
    $http('POST', "$app/admin/followers/remove", [], http_build_query(['_csrf' => $csrf(), 'actor' => 'https://dave.example/users/dave']), true);
    t('remove follower sends Reject', $httpStore->follower('https://dave.example/users/dave') === null && $httpStore->recentDeliveries(1)[0]['type'] === 'Reject' && $httpStore->recentDeliveries(1)[0]['inbox'] === 'https://dave.example/users/dave/inbox');
    t('remove without sign-in refused', (function () use ($http, $app, $httpStore) {
        $httpStore->addFollower('https://erin.example/u', 'https://erin.example/u/inbox', null, 'f');
        $http('POST', "$app/admin/followers/remove", [], 'actor=https%3A%2F%2Ferin.example%2Fu');
        return $httpStore->follower('https://erin.example/u') !== null;
    })());
    $http('POST', "$app/admin/logout", [], http_build_query(['_csrf' => $csrf()]), true);

    foreach ($servers as $s) { proc_terminate($s); proc_close($s); }
}

foreach (['sessions', 'media'] as $sub) { array_map('unlink', glob("$dir/$sub/*") ?: []); @rmdir("$dir/$sub"); }
array_map('unlink', array_filter(glob("$dir/*") ?: [], 'is_file'));
@rmdir($dir);
echo $fail === 0 ? "All $n tests passed\n" : "$fail of $n tests failed\n";
exit($fail === 0 ? 0 : 1);
