<?php
session_start();
error_reporting(0);
include('../includes/dbconnection.php');

if (!$_SESSION['userId']) {
    http_response_code(403);
    exit();
}

$memberId = isset($_GET['id']) ? (int)$_GET['id'] : (int)$_SESSION['userId'];
$isStaff = $_SESSION['ROLE_ADMIN'] || $_SESSION['ROLE_MANAGER'] || $_SESSION['ROLE_INSTRUCTOR'];
if ($memberId != $_SESSION['userId'] && !$isStaff) {
    http_response_code(403);
    exit();
}

$query = $dbh->prepare("SELECT LastName, FirstName FROM myclub_member WHERE ID = :id");
$query->bindParam(':id', $memberId, PDO::PARAM_INT);
$query->execute();
$member = $query->fetch(PDO::FETCH_OBJ);

$photo = $member ? "../documents/" . $member->LastName . " " . $member->FirstName . "/photo.png" : null;
if (!$photo || !is_file($photo)) {
    http_response_code(404);
    exit();
}

header("Content-Type: image/png");
header("Content-Length: " . filesize($photo));
header("Cache-Control: private, no-cache");
if (isset($_GET['download'])) {
    header("Content-Disposition: attachment; filename=\"" . $member->LastName . "_" . $member->FirstName . ".png\"");
}
readfile($photo);
exit();
