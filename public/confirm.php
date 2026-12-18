<?php
declare(strict_types=1);
$token = (string)($_GET['token'] ?? '');
header('Location: p.php?t=' . rawurlencode($token), true, 302);
exit;
