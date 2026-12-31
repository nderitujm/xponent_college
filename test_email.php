
<?php

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

require_once __DIR__ . '/vendor/autoload.php';

$mailConfig = require __DIR__ . '/config/mail.php';

$mail = new PHPMailer(true);

try {
    $mail->isSMTP();

    $mail->Host       = $mailConfig['host'];
    $mail->SMTPAuth   = true;
    $mail->Username   = $mailConfig['username'];
    $mail->Password   = $mailConfig['password'];
    $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
    $mail->Port       = $mailConfig['port'];

    $mail->setFrom(
        $mailConfig['from_email'],
        $mailConfig['from_name']
    );

    $mail->addAddress('jamesmwanginderituboot@gmail.com');

    $mail->isHTML(true);
    $mail->Subject = 'Xponent College SMTP Test';

    $mail->Body = '
        <h2>Xponent Global Technical Training College</h2>
        <p>Congratulations! Your Gmail SMTP configuration is working.</p>
        <p>PHPMailer has successfully sent this test email.</p>
    ';

    $mail->AltBody = 'Xponent College SMTP test successful.';

    $mail->send();

    echo 'SUCCESS: Test email sent successfully.';

} catch (Exception $e) {

    error_log('SMTP test error: ' . $mail->ErrorInfo);

    echo 'EMAIL FAILED. Check the PHP error log for details.';
}
