<?php

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

require_once __DIR__ . '/lib/PHPMailer/Exception.php';
require_once __DIR__ . '/lib/PHPMailer/PHPMailer.php';
require_once __DIR__ . '/lib/PHPMailer/SMTP.php';
require_once __DIR__ . '/mailconfig.php';

/**
 * All application e-mails go through the myclub_mail_queue table and are sent
 * by authenticated SMTP with the MX Plan account, within the hourly quota.
 */
class Mailer
{
    private PDO $dbh;

    public function __construct(PDO $dbh)
    {
        $this->dbh = $dbh;
    }

    /** Queue a message. Returns false if an address is invalid. */
    public function queue(string $to, string $subject, string $htmlBody, ?string $replyTo = null): bool
    {
        $to = trim($to);
        $replyTo = $replyTo !== null ? trim($replyTo) : null;
        if (!filter_var($to, FILTER_VALIDATE_EMAIL) || ($replyTo && !filter_var($replyTo, FILTER_VALIDATE_EMAIL))) {
            return false;
        }
        $subject = str_replace(["\r", "\n"], ' ', $subject);

        $query = $this->dbh->prepare("INSERT INTO myclub_mail_queue (Recipient, ReplyTo, Subject, Body) VALUES (:to, :reply, :subject, :body)");
        $query->bindParam(':to', $to, PDO::PARAM_STR);
        $query->bindParam(':reply', $replyTo, PDO::PARAM_STR);
        $query->bindParam(':subject', $subject, PDO::PARAM_STR);
        $query->bindParam(':body', $htmlBody, PDO::PARAM_STR);
        return $query->execute();
    }

    /** Number of e-mails that may still be sent this hour. */
    public function remainingQuota(): int
    {
        $sent = $this->dbh->query("SELECT COUNT(*) FROM myclub_mail_queue WHERE SentAt > NOW() - INTERVAL 1 HOUR")->fetchColumn();
        return max(0, MAIL_HOURLY_LIMIT - (int)$sent);
    }

    /** Number of e-mails still waiting. */
    public function pendingCount(): int
    {
        return (int)$this->dbh->query("SELECT COUNT(*) FROM myclub_mail_queue WHERE SentAt IS NULL AND Attempts < 3")->fetchColumn();
    }

    /** Send pending messages within the hourly quota. Returns the number sent. */
    public function processQueue(): int
    {
        $limit = $this->remainingQuota();
        if ($limit === 0) {
            return 0;
        }
        $query = $this->dbh->prepare("SELECT * FROM myclub_mail_queue WHERE SentAt IS NULL AND Attempts < 3 ORDER BY ID LIMIT :limit");
        $query->bindValue(':limit', $limit, PDO::PARAM_INT);
        $query->execute();
        $messages = $query->fetchAll(PDO::FETCH_OBJ);
        if (!$messages) {
            return 0;
        }

        $mail = $this->createSmtpMailer();
        $mail->SMTPKeepAlive = true;
        $sent = 0;
        foreach ($messages as $message) {
            try {
                $mail->clearAddresses();
                $mail->clearReplyTos();
                $mail->addAddress($message->Recipient);
                if ($message->ReplyTo) {
                    $mail->addReplyTo($message->ReplyTo);
                }
                $mail->Subject = $message->Subject;
                $mail->msgHTML($message->Body);
                $mail->send();
                $update = $this->dbh->prepare("UPDATE myclub_mail_queue SET SentAt = NOW(), Attempts = Attempts + 1, LastError = NULL WHERE ID = :id");
                $update->execute([':id' => $message->ID]);
                $sent++;
            } catch (Exception $e) {
                $update = $this->dbh->prepare("UPDATE myclub_mail_queue SET Attempts = Attempts + 1, LastError = :error WHERE ID = :id");
                $update->execute([':id' => $message->ID, ':error' => substr($mail->ErrorInfo, 0, 1000)]);
                $mail->getSMTPInstance()->reset();
            }
        }
        $mail->smtpClose();
        return $sent;
    }

    private function createSmtpMailer(): PHPMailer
    {
        $mail = new PHPMailer(true);
        $mail->isSMTP();
        $mail->Host = SMTP_HOST;
        $mail->Port = SMTP_PORT;
        $mail->SMTPAuth = SMTP_USER !== '';
        $mail->Username = SMTP_USER;
        $mail->Password = SMTP_PASS;
        $mail->SMTPSecure = defined('SMTP_SECURE') ? SMTP_SECURE
            : (SMTP_PORT == 465 ? PHPMailer::ENCRYPTION_SMTPS : PHPMailer::ENCRYPTION_STARTTLS);
        $mail->SMTPAutoTLS = $mail->SMTPSecure !== '';
        $mail->CharSet = PHPMailer::CHARSET_UTF8;
        $mail->setFrom(MAIL_FROM_ADDRESS, MAIL_FROM_NAME);
        $mail->isHTML(true);
        return $mail;
    }
}
