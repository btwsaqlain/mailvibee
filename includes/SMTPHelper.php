<?php
/**
 * SMTPHelper v6 - Production-Grade
 * Properly handles multi-line responses, attachments, and authentication
 */

class SMTPHelper {
    private $socket;
    private $timeout = 30;
    public $lastError = '';
    public $debug = [];
    public $serverFeatures = [];

    public function setTimeout($seconds) {
        $this->timeout = max(1, (int)$seconds);
        if ($this->socket) {
            stream_set_timeout($this->socket, $this->timeout);
        }
    }

    public function connect($host, $port, $secure = 'none') {
        try {
            $connectHost = ($secure === 'ssl' || $port == 465) ? 'ssl://' . $host : $host;
            $this->debug[] = "Connect to {$connectHost}:{$port}";
            $this->socket = @fsockopen($connectHost, $port, $errno, $errstr, 30);
            if (!$this->socket) throw new Exception("Connection failed: $errstr ($errno)");
            stream_set_timeout($this->socket, $this->timeout);
            $greeting = $this->readResponse();
            if (substr(strtok($greeting, "\n"), 0, 3) !== '220') {
                throw new Exception("Bad greeting: $greeting");
            }
            return true;
        } catch (Exception $e) {
            $this->lastError = $e->getMessage();
            return false;
        }
    }

    private function readResponse() {
        $response = '';
        $maxLines = 100;
        $count = 0;
        while ($count < $maxLines) {
            $line = @fgets($this->socket, 1024);
            if ($line === false || $line === '') {
                if ($response === '') throw new Exception("No response");
                break;
            }
            $response .= $line;
            $count++;
            if (strlen($line) >= 4 && substr($line, 3, 1) === ' ') break;
        }
        return rtrim($response);
    }

    private function code($r) { return substr(trim($r), 0, 3); }

    public function cmd($cmd) {
        $this->debug[] = "-> " . trim($cmd);
        if (!@fputs($this->socket, $cmd)) {
            $this->lastError = "Failed to send";
            return false;
        }
        $r = $this->readResponse();
        $this->debug[] = "<- " . substr(trim($r), 0, 200);
        return $r;
    }

    public function ehlo($domain = null) {
        if (!$domain) $domain = gethostname() ?: 'localhost';
        $r = $this->cmd("EHLO $domain\r\n");
        if (!$r || $this->code($r) !== '250') {
            $r = $this->cmd("HELO $domain\r\n");
            if (!$r || $this->code($r) !== '250') throw new Exception("EHLO/HELO failed: $r");
        }
        foreach (explode("\n", $r) as $line) {
            if (preg_match('/^250[ -](.+)$/', trim($line), $m)) {
                $this->serverFeatures[] = $m[1];
            }
        }
        return $r;
    }

    public function startTLS() {
        $r = $this->cmd("STARTTLS\r\n");
        if ($this->code($r) !== '220') return false;
        if (!@stream_socket_enable_crypto($this->socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
            throw new Exception("TLS upgrade failed");
        }
        $this->serverFeatures = [];
        $this->ehlo();
        return true;
    }

    public function authenticate($email, $password) {
        $authSupported = false;
        foreach ($this->serverFeatures as $f) {
            if (stripos($f, 'AUTH') === 0) { $authSupported = true; break; }
        }
        if (!$authSupported) return true;
        
        $r = $this->cmd("AUTH LOGIN\r\n");
        if ($this->code($r) !== '334') throw new Exception("AUTH rejected: $r");
        
        @fputs($this->socket, base64_encode($email) . "\r\n");
        $r = $this->readResponse();
        if ($this->code($r) !== '334') throw new Exception("Username rejected: $r");
        
        @fputs($this->socket, base64_encode($password) . "\r\n");
        $r = $this->readResponse();
        if ($this->code($r) !== '235') throw new Exception("Auth failed: $r");
        return true;
    }

    public function mailFrom($email) {
        $r = $this->cmd("MAIL FROM:<$email>\r\n");
        if ($this->code($r) !== '250') throw new Exception("MAIL FROM rejected: $r");
        return true;
    }

    public function rcptTo($email) {
        $r = $this->cmd("RCPT TO:<$email>\r\n");
        $code = $this->code($r);
        if ($code !== '250' && $code !== '251') throw new Exception("RCPT TO rejected: $r");
        return true;
    }

    public function data($message) {
        $r = $this->cmd("DATA\r\n");
        if ($this->code($r) !== '354') throw new Exception("DATA rejected: $r");
        $message = preg_replace('/^\./m', '..', $message);
        @fputs($this->socket, $message);
        @fputs($this->socket, "\r\n.\r\n");
        $r = $this->readResponse();
        if ($this->code($r) !== '250') throw new Exception("Message rejected: $r");
        return true;
    }

    public function quit() {
        if ($this->socket) {
            @fputs($this->socket, "QUIT\r\n");
            @fclose($this->socket);
            $this->socket = null;
        }
    }

    public function getDebug() { return $this->debug; }
}


/**
 * Email Message Builder - Builds RFC-compliant emails with attachments
 */
class EmailMessageBuilder {

    /**
     * Build complete email message (headers + body in one string)
     * 
     * @param array $params Required keys:
     *   - from (email), from_name, to (email), to_name, subject, 
     *     domain, html_body, attachments[] (optional)
     * @return array Contains 'message_id' and 'raw' (Complete RFC 5322 message)
     */
    public static function build(array $params) {
        $from         = $params['from'];
        $fromName     = $params['from_name'] ?? $params['from'];
        $to           = $params['to'];
        $toName       = $params['to_name'] ?? '';
        $subject      = $params['subject'];
        $domain       = $params['domain'];
        $htmlBody     = $params['html_body'];
        $textBody     = $params['text_body'] ?? self::htmlToPlain($htmlBody);
        $attachments  = $params['attachments'] ?? [];
        
        // TRACKING: Add pixel if tracking enabled
        $emailId = $params['email_id'] ?? null;
        $userId = $params['user_id'] ?? null;
        $trackOpens = $params['track_opens'] ?? false;
        $trackClicks = $params['track_clicks'] ?? false;
        $appSecret = $params['app_secret'] ?? null;
        $appUrl = $params['app_url'] ?? null;
        
        if ($emailId && $userId && $appSecret && $appUrl) {
            $hash = hash_hmac('sha256', "$emailId|$userId", $appSecret);
            $trackToken = "$emailId|$userId|$hash";
            $encodedToken = urlencode($trackToken);
            
            // TRACKING: Add pixel if tracking enabled
            if ($trackOpens) {
                $pixelUrl = rtrim($appUrl, '/') . '/portal/track.php?t=' . $encodedToken;
                $trackingPixel = '<img src="' . htmlspecialchars($pixelUrl) . '" width="1" height="1" alt="" style="border:0; margin:0;" />';
                $htmlBody .= "\n" . $trackingPixel;
            }
            
            // TRACKING: Rewrite links if click tracking enabled
            if ($trackClicks) {
                $htmlBody = preg_replace_callback(
                    '/<a\s+(?:[^>]*?\s+)?href=["\'](https?:\/\/[^"\']+)["\']([^>]*)>/i',
                    function($matches) use ($appUrl, $encodedToken) {
                        $originalUrl = $matches[1];
                        // Don't rewrite unsubscribe links or internal tracking links
                        if (strpos($originalUrl, '/portal/track.php') !== false || strpos($originalUrl, '/portal/click.php') !== false) {
                            return $matches[0];
                        }
                        
                        $clickUrl = rtrim($appUrl, '/') . '/portal/click.php?t=' . $encodedToken . '&url=' . urlencode(base64_encode($originalUrl));
                        
                        // Rebuild the <a> tag with the new href, preserving other attributes
                        // Note: we inject the tracking URL instead of the original
                        return str_replace('href="' . $originalUrl . '"', 'href="' . htmlspecialchars($clickUrl) . '"', $matches[0]);
                    },
                    $htmlBody
                );
            }
            // Log for debugging
            if ($trackOpens || $trackClicks) {
                @file_put_contents(__DIR__ . '/../uploads/tracking-emails.log',
                    date('Y-m-d H:i:s') . " | Email #{$emailId} | Tracking enabled (Opens: " . ($trackOpens ? 'Y' : 'N') . ", Clicks: " . ($trackClicks ? 'Y' : 'N') . ")\n",
                    FILE_APPEND
                );
            }
        } else {
            // Log why tracking wasn't added
            if (!$trackOpens && !$trackClicks) {
                @file_put_contents(__DIR__ . '/../uploads/tracking-emails.log',
                    date('Y-m-d H:i:s') . " | Email #{$emailId} | Tracking DISABLED\n",
                    FILE_APPEND
                );
            } elseif (!$emailId || !$userId) {
                @file_put_contents(__DIR__ . '/../uploads/tracking-emails.log',
                    date('Y-m-d H:i:s') . " | Missing emailId({$emailId}) or userId({$userId})\n",
                    FILE_APPEND
                );
            } elseif (!$appSecret) {
                @file_put_contents(__DIR__ . '/../uploads/tracking-emails.log',
                    date('Y-m-d H:i:s') . " | Missing APP_SECRET\n",
                    FILE_APPEND
                );
            } elseif (!$appUrl) {
                @file_put_contents(__DIR__ . '/../uploads/tracking-emails.log',
                    date('Y-m-d H:i:s') . " | Missing APP_URL\n",
                    FILE_APPEND
                );
            }
        }

        // Validate attachments (skip missing files)
        $validAttachments = [];
        foreach ($attachments as $att) {
            $path = $att['path'] ?? '';
            if (!empty($path) && file_exists($path) && is_readable($path)) {
                $validAttachments[] = [
                    'path' => $path,
                    'name' => $att['name'] ?? basename($path),
                ];
            }
        }

        // Build body and determine Content-Type
        if (!empty($validAttachments)) {
            $mixedBoundary = '=_Mixed_' . bin2hex(random_bytes(12));
            $contentType = "multipart/mixed; boundary=\"$mixedBoundary\"";
            $body = self::buildMixedBody($htmlBody, $textBody, $validAttachments, $mixedBoundary);
        } else {
            $altBoundary = '=_Alt_' . bin2hex(random_bytes(12));
            $contentType = "multipart/alternative; boundary=\"$altBoundary\"";
            $body = self::buildAlternativeBody($htmlBody, $textBody, $altBoundary);
        }

        // Build headers
        $messageId = '<' . time() . '.' . bin2hex(random_bytes(8)) . '@' . $domain . '>';
        $userAgents = [
            'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:115.0) Gecko/20100101 Thunderbird/115.0',
            'Apple Mail (2.3445.104.14)',
            'Microsoft Outlook for Mac 16.79.2 (24021622)',
        ];
        $userAgent = $userAgents[array_rand($userAgents)];

        $encodedFromName = self::encodeName($fromName);
        $fromHeader = $encodedFromName ? $encodedFromName . ' <' . $from . '>' : '<' . $from . '>';

        $encodedToName = self::encodeName($toName);
        $toHeader = $encodedToName ? $encodedToName . ' <' . $to . '>' : '<' . $to . '>';

        $headers = [];
        $headers[] = "Date: " . date('r');
        $headers[] = "From: $fromHeader";
        $headers[] = "To: $toHeader";
        $headers[] = "Subject: " . self::encodeSubject($subject);
        $headers[] = "Message-ID: $messageId";
        $headers[] = "MIME-Version: 1.0";
        $headers[] = "Content-Type: $contentType";
        $headers[] = "Reply-To: $fromHeader";
        $headers[] = "Return-Path: <$from>";
        $headers[] = "X-Mailer: $userAgent";
        $headers[] = "User-Agent: $userAgent";
        $headers[] = "X-Priority: 3";
        $headers[] = "Importance: Normal";

        if (!empty($params['in_reply_to'])) {
            $headers[] = "In-Reply-To: <" . trim($params['in_reply_to'], '<>') . ">";
        }
        if (!empty($params['references'])) {
            // Can be a string or array of references
            if (is_array($params['references'])) {
                $refs = array_map(function($r) { return "<" . trim($r, '<>') . ">"; }, $params['references']);
                $headers[] = "References: " . implode(" ", $refs);
            } else {
                $headers[] = "References: <" . trim($params['references'], '<>') . ">";
            }
        }

        // Combine: headers + blank line + body
        return [
            'message_id' => trim($messageId, '<>'),
            'raw' => implode("\r\n", $headers) . "\r\n\r\n" . $body
        ];
    }

    private static function buildAlternativeBody($htmlBody, $textBody, $boundary) {
        $body  = "--$boundary\r\n";
        $body .= "Content-Type: text/plain; charset=UTF-8\r\n";
        $body .= "Content-Transfer-Encoding: quoted-printable\r\n\r\n";
        $body .= quoted_printable_encode($textBody) . "\r\n\r\n";
        
        $body .= "--$boundary\r\n";
        $body .= "Content-Type: text/html; charset=UTF-8\r\n";
        $body .= "Content-Transfer-Encoding: quoted-printable\r\n\r\n";
        $body .= quoted_printable_encode(self::cleanHtml($htmlBody)) . "\r\n\r\n";
        
        $body .= "--$boundary--\r\n";
        return $body;
    }

    private static function buildMixedBody($htmlBody, $textBody, $attachments, $mixedBoundary) {
        $altBoundary = '=_Alt_' . bin2hex(random_bytes(12));
        
        // Start with the multipart/alternative section (text + html)
        $body  = "--$mixedBoundary\r\n";
        $body .= "Content-Type: multipart/alternative; boundary=\"$altBoundary\"\r\n\r\n";
        $body .= self::buildAlternativeBody($htmlBody, $textBody, $altBoundary);
        $body .= "\r\n";
        
        // Add each attachment
        foreach ($attachments as $att) {
            $fileName = $att['name'];
            $fileData = file_get_contents($att['path']);
            $mimeType = self::detectMimeType($att['path']);
            $encodedName = self::encodeFilename($fileName);
            
            $body .= "--$mixedBoundary\r\n";
            $body .= "Content-Type: $mimeType; name=\"$encodedName\"\r\n";
            $body .= "Content-Transfer-Encoding: base64\r\n";
            $body .= "Content-Disposition: attachment; filename=\"$encodedName\"\r\n\r\n";
            $body .= chunk_split(base64_encode($fileData), 76, "\r\n") . "\r\n";
        }
        
        $body .= "--$mixedBoundary--\r\n";
        return $body;
    }

    private static function detectMimeType($path) {
        if (function_exists('finfo_open')) {
            $finfo = @finfo_open(FILEINFO_MIME_TYPE);
            if ($finfo) {
                $mime = @finfo_file($finfo, $path);
                @finfo_close($finfo);
                if ($mime) return $mime;
            }
        }
        if (function_exists('mime_content_type')) {
            $mime = @mime_content_type($path);
            if ($mime) return $mime;
        }
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $mimes = [
            'pdf'=>'application/pdf','doc'=>'application/msword',
            'docx'=>'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'xls'=>'application/vnd.ms-excel',
            'xlsx'=>'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'jpg'=>'image/jpeg','jpeg'=>'image/jpeg','png'=>'image/png','gif'=>'image/gif',
            'zip'=>'application/zip','txt'=>'text/plain','csv'=>'text/csv',
        ];
        return $mimes[$ext] ?? 'application/octet-stream';
    }

    private static function encodeName($name) {
        $name = trim($name);
        if ($name === '') return '';
        
        // If the name is simple (letters, numbers, spaces, hyphens, underscores),
        // return it completely raw. Do not wrap in quotes or base64. 
        // Gmail aggressively strips names from shared IPs if they are excessively encoded.
        if (preg_match('/^[a-zA-Z0-9\s\-_]+$/', $name)) {
            return $name;
        }
        
        // For anything with commas, quotes, emojis, or accents, Base64 encode it.
        return '=?UTF-8?B?' . base64_encode($name) . '?=';
    }

    private static function encodeSubject($subject) {
        if (preg_match('/[\x80-\xff]/', $subject) || strlen($subject) > 70) {
            return '=?UTF-8?B?' . base64_encode($subject) . '?=';
        }
        return $subject;
    }

    private static function encodeFilename($name) {
        if (preg_match('/[\x80-\xff]/', $name)) {
            return '=?UTF-8?B?' . base64_encode($name) . '?=';
        }
        return $name;
    }

    private static function cleanHtml($html) {
        $html = preg_replace('/<script[^>]*>.*?<\/script>/is', '', $html);
        $html = preg_replace('/<iframe[^>]*>.*?<\/iframe>/is', '', $html);
        if (stripos($html, '<html') === false) {
            $html = '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body>' . $html . '</body></html>';
        }
        return $html;
    }

    private static function htmlToPlain($html) {
        $text = preg_replace('/<br\s*\/?>/i', "\n", $html);
        $text = preg_replace('/<\/p>/i', "\n\n", $text);
        $text = preg_replace('/<\/div>/i', "\n", $text);
        $text = strip_tags($text);
        $text = html_entity_decode($text, ENT_QUOTES, 'UTF-8');
        return preg_replace('/\n{3,}/', "\n\n", trim($text));
    }
}

/**
 * Sends a transactional email (e.g. password resets, verifications, admin notices)
 * using the globally configured SYS_SMTP_* constants. Falls back to mail() if not configured.
 */
function sendSystemEmail($to, $subject, $body) {
    if (defined('SYS_SMTP_HOST') && SYS_SMTP_HOST !== '') {
        $smtp = new SMTPHelper();
        if ($smtp->connect(SYS_SMTP_HOST, SYS_SMTP_PORT, SYS_SMTP_SECURE)) {
            if ($smtp->ehlo() && (SYS_SMTP_SECURE !== 'ssl' ? $smtp->startTLS() : true)) {
                if ($smtp->authenticate(SYS_SMTP_USER, SYS_SMTP_PASS)) {
                    $fromName = defined('SYS_SMTP_FROM_NAME') ? SYS_SMTP_FROM_NAME : 'MailVibee System';
                    $fromEmail = SYS_SMTP_USER;
                    $headers = [
                        "From: \"$fromName\" <$fromEmail>",
                        "To: $to",
                        "Subject: $subject",
                        "Date: " . date('r'),
                        "MIME-Version: 1.0",
                        "Content-Type: text/plain; charset=utf-8"
                    ];
                    $smtp->mailFrom($fromEmail);
                    $smtp->rcptTo($to);
                    $success = $smtp->data(implode("\r\n", $headers) . "\r\n\r\n" . $body);
                    $smtp->quit();
                    if ($success) return true;
                }
            }
            $smtp->quit();
        }
    }
    
    // Fallback to PHP native mail()
    $headers = "From: noreply@" . ($_SERVER['HTTP_HOST'] ?? 'mailvibee.com') . "\r\n" .
               "Reply-To: noreply@" . ($_SERVER['HTTP_HOST'] ?? 'mailvibee.com') . "\r\n" .
               "X-Mailer: PHP/" . phpversion();
    return @mail($to, $subject, $body, $headers);
}
