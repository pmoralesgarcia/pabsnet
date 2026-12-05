<?php

namespace Studio;

/**
 * A minimal S3 client (PUT and DELETE) with AWS Signature Version 4, for Backblaze B2's
 * S3-compatible API or any other S3 service. Path-style URLs: {endpoint}/{bucket}/{key}.
 */
final class S3
{
    /** @var null|callable(string, string, array, ?string): array{0:int, 1:string} For tests. */
    public $http = null;

    public function __construct(
        private string $endpoint,
        private string $region,
        private string $bucket,
        private string $keyId,
        private string $secret,
    ) {
        $this->endpoint = rtrim($endpoint, '/');
        if (!str_starts_with($this->endpoint, 'https://')) {
            throw new \RuntimeException('The S3 endpoint must start with https://');
        }
    }

    public function putFile(string $key, string $path, string $contentType, string $cacheControl = 'public, max-age=31536000, immutable'): void
    {
        $bytes = file_get_contents($path);
        if ($bytes === false) {
            throw new \RuntimeException('Could not read the uploaded file.');
        }
        $this->request('PUT', $key, $bytes, ['content-type' => $contentType, 'cache-control' => $cacheControl], 'upload');
    }

    public function delete(string $key): void
    {
        $this->request('DELETE', $key, '', [], 'delete', [404]);
    }

    private function request(string $method, string $key, string $body, array $headers, string $step, array $okExtra = []): void
    {
        $path = '/' . rawurlencode($this->bucket) . '/' . implode('/', array_map('rawurlencode', explode('/', $key)));
        $host = (string) parse_url($this->endpoint, PHP_URL_HOST);
        $basePath = rtrim((string) parse_url($this->endpoint, PHP_URL_PATH), '/');
        $headers['host'] = $host;
        $headers['x-amz-content-sha256'] = hash('sha256', $body);
        $headers['x-amz-date'] = gmdate('Ymd\THis\Z');
        $headers['authorization'] = self::authorization($method, $basePath . $path, '', $headers, $headers['x-amz-content-sha256'], $this->region, 's3', $this->keyId, $this->secret);
        $lines = [];
        foreach ($headers as $name => $value) {
            if ($name !== 'host') {
                $lines[] = "$name: $value";
            }
        }
        $lastError = '';
        for ($attempt = 0; $attempt < 2; $attempt++) {
            try {
                [$status, $response] = ($this->http ?? [self::class, 'send'])($method, $this->endpoint . $path, $lines, $body);
            } catch (\RuntimeException $e) {
                $lastError = $e->getMessage();
                continue;
            }
            if (($status >= 200 && $status < 300) || in_array($status, $okExtra, true)) {
                return;
            }
            // S3 errors are XML: <Code>...</Code><Message>...</Message>. Neither holds credentials.
            preg_match('~<Message>(.*?)</Message>~s', $response, $m);
            $lastError = 'HTTP ' . $status . (isset($m[1]) ? ': ' . html_entity_decode($m[1]) : '');
            if ($status < 500 && $status !== 408) {
                break; // A rejected request will not get better on retry.
            }
        }
        throw new \RuntimeException('The bucket would not ' . $step . ' the file (' . $lastError . ').');
    }

    /**
     * The SigV4 Authorization header. Headers are lowercase name => value, and every one is signed.
     * Public and static so it can be checked against AWS's published test vectors.
     */
    public static function authorization(string $method, string $path, string $query, array $headers, string $payloadHash, string $region, string $service, string $keyId, string $secret): string
    {
        $amzDate = $headers['x-amz-date'];
        $date = substr($amzDate, 0, 8);
        ksort($headers);
        $canonicalHeaders = '';
        foreach ($headers as $name => $value) {
            $canonicalHeaders .= strtolower($name) . ':' . trim(preg_replace('/\s+/', ' ', (string) $value)) . "\n";
        }
        $signed = implode(';', array_map('strtolower', array_keys($headers)));
        $canonical = implode("\n", [$method, $path, $query, $canonicalHeaders, $signed, $payloadHash]);
        $scope = "$date/$region/$service/aws4_request";
        $toSign = implode("\n", ['AWS4-HMAC-SHA256', $amzDate, $scope, hash('sha256', $canonical)]);
        $k = hash_hmac('sha256', $date, 'AWS4' . $secret, true);
        $k = hash_hmac('sha256', $region, $k, true);
        $k = hash_hmac('sha256', $service, $k, true);
        $k = hash_hmac('sha256', 'aws4_request', $k, true);
        $signature = hash_hmac('sha256', $toSign, $k);
        return "AWS4-HMAC-SHA256 Credential=$keyId/$scope, SignedHeaders=$signed, Signature=$signature";
    }

    /** @return array{0:int, 1:string} */
    public static function send(string $method, string $url, array $headers, ?string $body): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => array_merge($headers, ['Expect:']),
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 300,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false, // Never carry a signature to another host.
        ]);
        if ($body !== null && $body !== '') {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $response = curl_exec($ch);
        if ($response === false) {
            throw new \RuntimeException('Could not reach the bucket: ' . curl_error($ch));
        }
        return [(int) curl_getinfo($ch, CURLINFO_HTTP_CODE), (string) $response];
    }
}
