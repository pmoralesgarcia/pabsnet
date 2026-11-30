<?php
// Stands in for the Dockerfile's rewrite rule under PHP's built-in server. Local tests only.
if (parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) === '/style.css') {
    return false;
}
require __DIR__ . '/../public/index.php';
