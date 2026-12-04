<?php

// Router for the PHP development server. Use with -t public.
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path && $path !== '/' && is_file(dirname(__DIR__) . '/public' . $path)) {
    return false;
}
require dirname(__DIR__) . '/public/index.php';
