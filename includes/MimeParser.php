<?php

class MimeParser {
    public static function parse($rawMsg) {
        $result = [
            'message_id' => '',
            'in_reply_to' => '',
            'references' => '',
            'from_email' => '',
            'from_name' => '',
            'to_email' => '',
            'subject' => '',
            'date' => '',
            'body_text' => '',
            'body_html' => ''
        ];

        // Split headers and body
        $parts = explode("\r\n\r\n", $rawMsg, 2);
        if (count($parts) < 2) {
            $parts = explode("\n\n", $rawMsg, 2); // Fallback for LF only
        }

        if (count($parts) < 2) return $result;
        
        $headerStr = $parts[0];
        $bodyStr = $parts[1];

        // Parse Headers
        // Unfold multi-line headers
        $headerStr = preg_replace("/\r?\n[ \t]+/", ' ', $headerStr);
        $lines = preg_split("/\r?\n/", $headerStr);
        $headers = [];
        
        foreach ($lines as $line) {
            $pos = strpos($line, ':');
            if ($pos !== false) {
                $key = strtolower(trim(substr($line, 0, $pos)));
                $val = trim(substr($line, $pos + 1));
                $headers[$key] = $val;
            }
        }

        $result['message_id'] = self::extractId($headers['message-id'] ?? '');
        $result['in_reply_to'] = self::extractId($headers['in-reply-to'] ?? '');
        $result['references'] = self::extractId($headers['references'] ?? '');
        $result['subject'] = self::decodeHeader($headers['subject'] ?? '');
        $result['date'] = $headers['date'] ?? '';

        // Extract From
        $from = self::decodeHeader($headers['from'] ?? '');
        if (preg_match('/(.*?)<([^>]+)>/', $from, $m)) {
            $result['from_name'] = trim($m[1], " \"'");
            $result['from_email'] = trim($m[2]);
        } else {
            $result['from_email'] = trim($from);
        }

        // Extract To
        $to = self::decodeHeader($headers['to'] ?? '');
        if (preg_match('/(.*?)<([^>]+)>/', $to, $m)) {
            $result['to_email'] = trim($m[2]);
        } else {
            $result['to_email'] = trim($to);
        }

        // Parse Content-Type to find boundary
        $contentType = $headers['content-type'] ?? 'text/plain';
        $boundary = '';
        if (preg_match('/boundary="?([^";\r\n]+)"?/i', $contentType, $m)) {
            $boundary = $m[1];
        }

        if ($boundary) {
            self::parseMultipart($bodyStr, $boundary, $result);
        } else {
            // Single part
            $encoding = strtolower($headers['content-transfer-encoding'] ?? '');
            $decoded = self::decodeBody($bodyStr, $encoding);
            if (strpos(strtolower($contentType), 'text/html') !== false) {
                $result['body_html'] = $decoded;
            } else {
                $result['body_text'] = $decoded;
            }
        }

        return $result;
    }

    private static function parseMultipart($bodyStr, $boundary, &$result) {
        $parts = explode("--$boundary", $bodyStr);
        foreach ($parts as $part) {
            $part = trim($part);
            if ($part === '' || $part === '--') continue;

            $subParts = explode("\r\n\r\n", $part, 2);
            if (count($subParts) < 2) {
                $subParts = explode("\n\n", $part, 2);
            }
            if (count($subParts) < 2) continue;

            $headerStr = preg_replace("/\r?\n[ \t]+/", ' ', $subParts[0]);
            $lines = preg_split("/\r?\n/", $headerStr);
            $headers = [];
            foreach ($lines as $line) {
                $pos = strpos($line, ':');
                if ($pos !== false) {
                    $key = strtolower(trim(substr($line, 0, $pos)));
                    $val = trim(substr($line, $pos + 1));
                    $headers[$key] = $val;
                }
            }

            $contentType = $headers['content-type'] ?? 'text/plain';
            $encoding = strtolower($headers['content-transfer-encoding'] ?? '');
            
            $subBoundary = '';
            if (preg_match('/boundary="?([^";\r\n]+)"?/i', $contentType, $m)) {
                $subBoundary = $m[1];
            }

            if ($subBoundary) {
                self::parseMultipart($subParts[1], $subBoundary, $result);
            } else {
                $decoded = self::decodeBody(trim($subParts[1]), $encoding);
                if (strpos(strtolower($contentType), 'text/html') !== false) {
                    if (empty($result['body_html'])) $result['body_html'] = $decoded;
                } elseif (strpos(strtolower($contentType), 'text/plain') !== false) {
                    if (empty($result['body_text'])) $result['body_text'] = $decoded;
                }
            }
        }
    }

    private static function decodeBody($body, $encoding) {
        if ($encoding === 'base64') {
            return base64_decode($body);
        } elseif ($encoding === 'quoted-printable') {
            return quoted_printable_decode($body);
        }
        return $body;
    }

    private static function decodeHeader($str) {
        if (function_exists('mb_decode_mimeheader')) {
            // mb_decode_mimeheader has a bug where it fails to replace _ with space in Q-encoded headers.
            $str = preg_replace_callback('/(=\?[^?]+\?Q\?)([^?]+)(\?=)/i', function($m) {
                return $m[1] . str_replace('_', '=20', $m[2]) . $m[3];
            }, $str);
            return mb_decode_mimeheader($str);
        }
        // Very basic fallback
        return preg_replace_callback('/=\?([^?]+)\?(Q|B)\?([^?]+)\?=/i', function($m) {
            if (strtoupper($m[2]) == 'B') return base64_decode($m[3]);
            if (strtoupper($m[2]) == 'Q') return quoted_printable_decode(str_replace('_', ' ', $m[3]));
            return $m[0];
        }, $str);
    }

    private static function extractId($str) {
        if (preg_match('/<([^>]+)>/', $str, $m)) {
            return $m[1];
        }
        return trim($str);
    }
}
