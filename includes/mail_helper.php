<?php
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

require_once __DIR__ . '/env_helper.php';

// Mencegah error jika dipanggil berulang kali
if (class_exists('MailHelper')) return;
class MailHelper {
    public static function sendNotification($toEmail, $subject, $messageHTML) {
        $smtpHost = $_ENV['MAIL_HOST'] ?? '';
        $smtpUser = $_ENV['MAIL_USERNAME'] ?? '';
        $smtpPass = $_ENV['MAIL_PASSWORD'] ?? '';
        if ($smtpHost === '' || $smtpUser === '' || $smtpPass === '') {
            error_log('Email tidak terkirim: MAIL_HOST, MAIL_USERNAME, atau MAIL_PASSWORD belum diisi di .env');
            return false;
        }

        $phpMailerFound = false;
        $currentDir = __DIR__;
        
        // 1. Coba Composer Autoload dulu (Cara paling disarankan)
        for ($i = 0; $i < 6; $i++) {
            $autoLoadPath = $currentDir . '/vendor/autoload.php';
            if (file_exists($autoLoadPath)) {
                require_once $autoLoadPath;
                if (class_exists('PHPMailer\PHPMailer\PHPMailer')) {
                    $phpMailerFound = true;
                    break;
                }
            }
            $currentDir = dirname($currentDir);
        }

        // 2. Jika autoload gagal, coba require manual seperti sebelumnya
        if (!$phpMailerFound) {
            $currentDir = __DIR__;
            for ($i = 0; $i < 6; $i++) {
                $checkPath1 = $currentDir . '/vendor/phpmailer/phpmailer/src/';
                $checkPath2 = $currentDir . '/vendor/phpmailer/src/';
                
                if (file_exists($checkPath1 . 'PHPMailer.php')) {
                    require_once $checkPath1 . 'Exception.php';
                    require_once $checkPath1 . 'PHPMailer.php';
                    require_once $checkPath1 . 'SMTP.php';
                    $phpMailerFound = true;
                    break;
                } elseif (file_exists($checkPath2 . 'PHPMailer.php')) {
                    require_once $checkPath2 . 'Exception.php';
                    require_once $checkPath2 . 'PHPMailer.php';
                    require_once $checkPath2 . 'SMTP.php';
                    $phpMailerFound = true;
                    break;
                }
                $currentDir = dirname($currentDir);
            }
        }

        if (!$phpMailerFound || !class_exists('PHPMailer\PHPMailer\PHPMailer')) {
            error_log('PHPMailer class not found.');
            return false;
        }

        $mail = new PHPMailer(true);
        try {
            $mail->isSMTP();
            $mail->Host       = $smtpHost;
            $mail->SMTPAuth   = true;
            $mail->Username   = $smtpUser;
            $mail->Password   = $smtpPass;
            $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS; 
            $mail->Port       = (int) ($_ENV['MAIL_PORT'] ?? 465);
            
            $mail->SMTPOptions = array(
                'ssl' => array(
                    'verify_peer' => false,
                    'verify_peer_name' => false,
                    'allow_self_signed' => true
                )
            );

            $mail->setFrom($smtpUser, 'Admin Panitia');

            if (is_array($toEmail)) {
                foreach ($toEmail as $email) {
                    $mail->addAddress($email);
                }
            } else {
                $mail->addAddress($toEmail);
            }

            $mail->isHTML(true);
            $mail->Subject = $subject;
            $mail->Body    = $messageHTML;

            $mail->send();
            return true;
        } catch (\Exception $e) {
            error_log('Email tidak terkirim: ' . $mail->ErrorInfo);
            return false;
        }
    }
}
