<?php
/**
 * 鲨鱼码 - 退出登录
 */
require_once __DIR__ . '/lib/hz.php';
shark_session_start();
$_SESSION = [];
session_destroy();
header('Location: index.php');
exit;
