<?php

if (parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) === '/') {
    header('Location: /tech', true, 302);
    exit;
}

require '/srv/raff/index.php';
