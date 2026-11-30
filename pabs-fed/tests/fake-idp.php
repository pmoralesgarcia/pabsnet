<?php
// A stand-in OIDC provider and IndieAuth site for tests/run.php, run under PHP's built-in server.
// Local tests only. It approves every sign-in at once, as whoever FAKE_SUB/FAKE_EMAIL/FAKE_ME say.

$base = 'http://' . $_SERVER['HTTP_HOST'];
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$dir = getenv('FAKE_DIR');
$key = file_get_contents("$dir/key.pem");
$b64 = fn($s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
$json = function ($doc) { header('Content-Type: application/json'); echo json_encode($doc, JSON_UNESCAPED_SLASHES); exit; };
$who = json_decode((string) @file_get_contents("$dir/who.json"), true) ?: [];

switch ($path) {
    case '/.well-known/openid-configuration':
        $json(['issuer' => $base, 'authorization_endpoint' => "$base/authorize", 'token_endpoint' => "$base/token", 'jwks_uri' => "$base/jwks"]);
    case '/jwks':
        $d = openssl_pkey_get_details(openssl_pkey_get_private($key));
        $json(['keys' => [['kty' => 'RSA', 'kid' => 'k1', 'alg' => 'RS256', 'n' => $b64($d['rsa']['n']), 'e' => $b64($d['rsa']['e'])]]]);
    case '/authorize':
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            // IndieAuth code redemption at the authorization endpoint.
            $saved = json_decode((string) @file_get_contents("$dir/code-" . basename($_POST['code'] ?? 'x')), true);
            $ok = $saved && hash_equals($saved['challenge'], $b64(hash('sha256', $_POST['code_verifier'] ?? '', true)));
            $ok ? $json(['me' => $who['me'] ?? '']) : (http_response_code(400) . $json(['error' => 'invalid_grant']));
        }
        $code = bin2hex(random_bytes(8));
        file_put_contents("$dir/code-$code", json_encode(['nonce' => $_GET['nonce'] ?? null, 'challenge' => $_GET['code_challenge'] ?? '']));
        header('Location: ' . $_GET['redirect_uri'] . '?' . http_build_query(['code' => $code, 'state' => $_GET['state'] ?? '']), true, 302);
        exit;
    case '/token':
        $saved = json_decode((string) @file_get_contents("$dir/code-" . basename($_POST['code'] ?? 'x')), true);
        if (!$saved || !hash_equals($saved['challenge'], $b64(hash('sha256', $_POST['code_verifier'] ?? '', true)))) {
            http_response_code(400);
            $json(['error' => 'invalid_grant']);
        }
        $claims = ['iss' => $base, 'aud' => $who['aud'] ?? 'fed-test', 'sub' => $who['sub'] ?? 'someone', 'email' => $who['email'] ?? '', 'exp' => time() + 300, 'iat' => time(), 'nonce' => $saved['nonce']];
        $input = $b64(json_encode(['alg' => 'RS256', 'kid' => 'k1', 'typ' => 'JWT'])) . '.' . $b64(json_encode($claims));
        openssl_sign($input, $sig, $key, OPENSSL_ALGO_SHA256);
        $json(['access_token' => 'x', 'token_type' => 'Bearer', 'id_token' => $input . '.' . $b64($sig)]);
    case '/me':
        header('Content-Type: text/html');
        echo '<!doctype html><link rel="authorization_endpoint" href="/authorize"><p>me</p>';
        exit;
}
http_response_code(404);
