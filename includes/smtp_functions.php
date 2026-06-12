<?php
function getSMTPResponse($smtp) {
    $response = '';
    while ($str = fgets($smtp, 515)) {
        $response .= $str;
        if (substr($str, 3, 1) == ' ') {
            break;
        }
    }
    return $response;
}

function sendEmailViaSMTP($to, $subject, $html_message, $alt_message = '', $config) {
    $smtp = null;
    
    try {
        $connect_host = $config['host'];
        if ($config['encryption'] == 'ssl') {
            $connect_host = 'ssl://' . $config['host'];
        }
        
        $smtp = fsockopen($connect_host, $config['port'], $errno, $errstr, 30);
        
        if (!$smtp) {
            throw new Exception("Failed to connect: $errstr ($errno)");
        }
        
        $response = getSMTPResponse($smtp);
        if (substr($response, 0, 3) != '220') {
            throw new Exception("Connection failed: $response");
        }
        
        fputs($smtp, "EHLO " . gethostname() . "\r\n");
        $response = getSMTPResponse($smtp);
        if (substr($response, 0, 3) != '250') {
            fputs($smtp, "HELO " . gethostname() . "\r\n");
            $response = getSMTPResponse($smtp);
            if (substr($response, 0, 3) != '250') {
                throw new Exception("HELO/EHLO failed: $response");
            }
        }
        
        if ($config['encryption'] == 'tls') {
            fputs($smtp, "STARTTLS\r\n");
            $response = getSMTPResponse($smtp);
            if (substr($response, 0, 3) != '220') {
                throw new Exception("STARTTLS failed: $response");
            }
            
            $crypto_method = STREAM_CRYPTO_METHOD_TLS_CLIENT;
            if (defined('STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT')) {
                $crypto_method = $crypto_method | STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT;
            }
            if (defined('STREAM_CRYPTO_METHOD_TLSv1_1_CLIENT')) {
                $crypto_method = $crypto_method | STREAM_CRYPTO_METHOD_TLSv1_1_CLIENT;
            }
            
            $crypto = stream_socket_enable_crypto($smtp, true, $crypto_method);
            if (!$crypto) {
                throw new Exception("Failed to enable TLS");
            }
            
            fputs($smtp, "EHLO " . gethostname() . "\r\n");
            $response = getSMTPResponse($smtp);
            if (substr($response, 0, 3) != '250') {
                throw new Exception("EHLO after TLS failed: $response");
            }
        }
        
        // Authenticate
        fputs($smtp, "AUTH LOGIN\r\n");
        $response = getSMTPResponse($smtp);
        if (substr($response, 0, 3) != '334') {
            throw new Exception("AUTH LOGIN failed: $response");
        }
        
        fputs($smtp, base64_encode($config['username']) . "\r\n");
        $response = getSMTPResponse($smtp);
        if (substr($response, 0, 3) != '334') {
            throw new Exception("Username failed: $response");
        }
        
        fputs($smtp, base64_encode($config['password']) . "\r\n");
        $response = getSMTPResponse($smtp);
        if (substr($response, 0, 3) != '235') {
            throw new Exception("Password failed: $response");
        }
        
        // Set from address
        fputs($smtp, "MAIL FROM: <" . $config['from_email'] . ">\r\n");
        $response = getSMTPResponse($smtp);
        if (substr($response, 0, 3) != '250') {
            throw new Exception("MAIL FROM failed: $response");
        }
        
        // Set recipient
        fputs($smtp, "RCPT TO: <$to>\r\n");
        $response = getSMTPResponse($smtp);
        if (substr($response, 0, 3) != '250') {
            throw new Exception("RCPT TO failed: $response");
        }
        
        // Send DATA command
        fputs($smtp, "DATA\r\n");
        $response = getSMTPResponse($smtp);
        if (substr($response, 0, 3) != '354') {
            throw new Exception("DATA command failed: $response");
        }
        
        // Prepare email headers
        $headers = "MIME-Version: 1.0\r\n";
        
        if (!empty($alt_message)) {
            $headers .= "Content-Type: multipart/alternative; boundary=\"boundary_alt\"\r\n";
        } else {
            $headers .= "Content-Type: text/html; charset=UTF-8\r\n";
        }
        
        $headers .= "Subject: $subject\r\n";
        $headers .= "From: " . $config['from_name'] . " <" . $config['from_email'] . ">\r\n";
        $headers .= "Reply-To: " . $config['from_email'] . "\r\n";
        $headers .= "To: $to\r\n";
        $headers .= "X-Mailer: PHP SMTP/" . phpversion() . "\r\n";
        $headers .= "Date: " . date('r') . "\r\n\r\n";
        
        // Build message body
        if (!empty($alt_message)) {
            $full_message = $headers;
            $full_message .= "--boundary_alt\r\n";
            $full_message .= "Content-Type: text/plain; charset=UTF-8\r\n";
            $full_message .= "Content-Transfer-Encoding: 7bit\r\n\r\n";
            $full_message .= $alt_message . "\r\n\r\n";
            $full_message .= "--boundary_alt\r\n";
            $full_message .= "Content-Type: text/html; charset=UTF-8\r\n";
            $full_message .= "Content-Transfer-Encoding: 7bit\r\n\r\n";
            $full_message .= $html_message . "\r\n\r\n";
            $full_message .= "--boundary_alt--\r\n";
        } else {
            $full_message = $headers . $html_message . "\r\n";
        }
        
        fputs($smtp, $full_message . "\r\n.\r\n");
        $response = getSMTPResponse($smtp);
        if (substr($response, 0, 3) != '250') {
            throw new Exception("Send data failed: $response");
        }
        
        fputs($smtp, "QUIT\r\n");
        fclose($smtp);
        
        return true;
        
    } catch (Exception $e) {
        if ($smtp) {
            fclose($smtp);
        }
        return false;
    }
}
?>