<?php
/**
 * Serve the admin worker under the assets route while retaining its current
 * registration scope and browser push subscription.
 */
$scope = rtrim(dirname(dirname($_SERVER['SCRIPT_NAME'] ?? '/assets/admin-worker.php')), '/') . '/';
header('Content-Type: application/javascript; charset=utf-8');
header('Cache-Control: no-cache, must-revalidate');
header('X-Content-Type-Options: nosniff');
header('Service-Worker-Allowed: ' . $scope);
readfile(dirname(__DIR__) . '/admin-sw.js');
