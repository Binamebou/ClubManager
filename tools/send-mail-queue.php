<?php
// OVH scheduled task (Hosting > Cron), every hour:
//   path: ClubManager/tools/send-mail-queue.php   language: PHP 8.5
// Sends queued e-mails that exceeded the hourly quota.
include(__DIR__ . '/../includes/dbconnection.php');
require_once(__DIR__ . '/../includes/mailer.php');

$mailer = new Mailer($dbh);
$sent = $mailer->processQueue();
$mailer->cleanupAttachments();
echo date('c') . " sent=$sent pending=" . $mailer->pendingCount() . "\n";

// Keep 90 days of history
$dbh->exec("DELETE FROM myclub_mail_queue WHERE SentAt < NOW() - INTERVAL 90 DAY");
