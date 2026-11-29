<?php

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

require_once __DIR__ . '/lib/PHPMailer/Exception.php';
require_once __DIR__ . '/lib/PHPMailer/PHPMailer.php';
require_once __DIR__ . '/lib/PHPMailer/SMTP.php';
require_once __DIR__ . '/mailconfig.php';

// 7 MB max per e-mail including base64 encoding (+33%)
defined('MAIL_ATTACHMENT_MAX_FILE') || define('MAIL_ATTACHMENT_MAX_FILE', 5 * 1024 * 1024);
defined('MAIL_ATTACHMENT_MAX_TOTAL') || define('MAIL_ATTACHMENT_MAX_TOTAL', 7 * 1024 * 1024);
defined('MAIL_ATTACHMENT_DIR') || define('MAIL_ATTACHMENT_DIR', __DIR__ . '/../var/mail-attachments');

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

    /**
     * Validate and store uploaded files (from a multiple file input) for a mailing.
     * Returns ['attachments' => [...]] or ['error' => message].
     */
    public static function storeUploadedAttachments(array $files): array
    {
        $attachments = [];
        $total = 0;
        $names = $files['name'] ?? [];
        foreach ($names as $i => $name) {
            if ($files['error'][$i] === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            $name = basename($name);
            if ($files['error'][$i] === UPLOAD_ERR_INI_SIZE || $files['error'][$i] === UPLOAD_ERR_FORM_SIZE
                || $files['size'][$i] > MAIL_ATTACHMENT_MAX_FILE) {
                return ['error' => "Le fichier \"$name\" dépasse la taille maximale de " . self::formatSize(MAIL_ATTACHMENT_MAX_FILE) . "."];
            }
            if ($files['error'][$i] !== UPLOAD_ERR_OK || !is_uploaded_file($files['tmp_name'][$i])) {
                return ['error' => "Le fichier \"$name\" n'a pas pu être téléchargé."];
            }
            $total += $files['size'][$i];
            $attachments[] = ['tmp' => $files['tmp_name'][$i], 'name' => $name];
        }
        if ($total > MAIL_ATTACHMENT_MAX_TOTAL) {
            return ['error' => "La taille totale des pièces jointes dépasse " . self::formatSize(MAIL_ATTACHMENT_MAX_TOTAL) . "."];
        }
        if (!$attachments) {
            return ['attachments' => []];
        }

        $dir = MAIL_ATTACHMENT_DIR . '/' . bin2hex(random_bytes(8));
        if (!mkdir($dir, 0700, true)) {
            return ['error' => "Impossible d'enregistrer les pièces jointes."];
        }
        $stored = [];
        foreach ($attachments as $i => $attachment) {
            $path = $dir . '/' . $i;
            if (!move_uploaded_file($attachment['tmp'], $path)) {
                return ['error' => "Impossible d'enregistrer les pièces jointes."];
            }
            $stored[] = ['path' => $path, 'name' => $attachment['name']];
        }
        return ['attachments' => $stored];
    }

    public static function formatSize(int $bytes): string
    {
        return $bytes >= 1048576 ? round($bytes / 1048576, 1) . ' Mo' : max(1, round($bytes / 1024)) . ' Ko';
    }

    /** Queue a message. Returns false if an address is invalid. */
    public function queue(string $to, string $subject, string $htmlBody, ?string $replyTo = null, array $attachments = []): bool
    {
        $to = trim($to);
        $replyTo = $replyTo !== null ? trim($replyTo) : null;
        if (!filter_var($to, FILTER_VALIDATE_EMAIL) || ($replyTo && !filter_var($replyTo, FILTER_VALIDATE_EMAIL))) {
            return false;
        }
        $subject = str_replace(["\r", "\n"], ' ', $subject);
        $attachmentsJson = $attachments ? json_encode($attachments) : null;

        $query = $this->dbh->prepare("INSERT INTO myclub_mail_queue (Recipient, ReplyTo, Subject, Body, Attachments) VALUES (:to, :reply, :subject, :body, :attachments)");
        $query->bindParam(':to', $to, PDO::PARAM_STR);
        $query->bindParam(':reply', $replyTo, PDO::PARAM_STR);
        $query->bindParam(':subject', $subject, PDO::PARAM_STR);
        $query->bindParam(':body', $htmlBody, PDO::PARAM_STR);
        $query->bindParam(':attachments', $attachmentsJson, PDO::PARAM_STR);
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
                $mail->clearAttachments();
                $mail->addAddress($message->Recipient);
                if ($message->ReplyTo) {
                    $mail->addReplyTo($message->ReplyTo);
                }
                foreach (json_decode($message->Attachments ?? '[]', true) ?: [] as $attachment) {
                    $mail->addAttachment($attachment['path'], $attachment['name'], PHPMailer::ENCODING_BASE64, PHPMailer::filenameToType($attachment['name']));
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
        $this->cleanupAttachments();
        return $sent;
    }

    /** Delete attachment folders no longer referenced by a message waiting to be sent. */
    public function cleanupAttachments(): void
    {
        if (!is_dir(MAIL_ATTACHMENT_DIR)) {
            return;
        }
        $pending = $this->dbh->query("SELECT DISTINCT Attachments FROM myclub_mail_queue WHERE SentAt IS NULL AND Attempts < 3 AND Attachments IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN);
        $inUse = [];
        foreach ($pending as $json) {
            foreach (json_decode($json, true) ?: [] as $attachment) {
                $inUse[realpath(dirname($attachment['path']))] = true;
            }
        }
        foreach (glob(MAIL_ATTACHMENT_DIR . '/*', GLOB_ONLYDIR) as $dir) {
            // Grace period: a mailing may still be queuing its messages
            if (!isset($inUse[realpath($dir)]) && filemtime($dir) < time() - 3600) {
                array_map('unlink', glob($dir . '/*'));
                rmdir($dir);
            }
        }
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
