<?php 
if (session_status() == PHP_SESSION_NONE) {
    session_start();
}
$isHttps = (
    (isset($_SERVER['HTTPS']) && strtolower($_SERVER['HTTPS']) === 'on') ||
    (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower(explode(',', $_SERVER['HTTP_X_FORWARDED_PROTO'])[0]) === 'https') ||
    (!empty($_SERVER['HTTP_X_FORWARDED_SSL']) && strtolower($_SERVER['HTTP_X_FORWARDED_SSL']) === 'on')
);
$link = $isHttps ? "https" : "http"; 
$link .= "://"; 
$link .= isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : 'localhost'; 
$link .= isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '/'; 
if(!isset($_SESSION['userdata']) && !strpos($link, 'login.php') && !strpos($link, 'register.php')){
	redirect('admin/login.php');
}
if(isset($_SESSION['userdata']) && strpos($link, 'login.php')){
	redirect('admin/index.php');
}
$module = array('','admin','faculty','student');
if(isset($_SESSION['userdata']) && (strpos($link, 'index.php') || strpos($link, 'admin/')) && (!isset($_SESSION['userdata']['login_type']) || $_SESSION['userdata']['login_type'] !=  1)){
	$loginType = isset($_SESSION['userdata']['login_type']) ? $_SESSION['userdata']['login_type'] : '';
	$target = isset($module[$loginType]) ? $module[$loginType] : '';
	echo "<script>alert('Access Denied!');location.replace('".base_url.$target."');</script>";
    exit;
}
