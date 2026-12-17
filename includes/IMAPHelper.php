<?php

class IMAPHelper {
    private $socket;
    public $lastError = '';
    private $tagCount = 1;

    public function connect($host, $port = 993, $secure = 'ssl') {
        $protocol = '';
        if ($secure === 'ssl' || $secure === 'tls') {
            $protocol = 'ssl://';
            if ($port == 143 && $secure == 'tls') {
                $protocol = 'tcp://'; // STARTTLS will be used
            }
        } else {
            $protocol = 'tcp://';
        }

        $context = stream_context_create([
            'ssl' => [
                'verify_peer' => false,
                'verify_peer_name' => false,
                'allow_self_signed' => true
            ]
        ]);

        $this->socket = @stream_socket_client(
            $protocol . $host . ':' . $port,
            $errno,
            $errstr,
            15,
            STREAM_CLIENT_CONNECT,
            $context
        );

        if (!$this->socket) {
            $this->lastError = "Connection failed: $errno $errstr";
            return false;
        }

        stream_set_timeout($this->socket, 15);
        
        $response = $this->getResponse('');
        if (strpos($response, '* OK') === false) {
            $this->lastError = "Invalid IMAP greeting";
            return false;
        }

        return true;
    }

    public function login($username, $password) {
        $cmd = 'LOGIN "' . addcslashes($username, '"\\') . '" "' . addcslashes($password, '"\\') . '"';
        $res = $this->sendCommand($cmd);
        if (!$this->isSuccess($res)) {
            $this->lastError = "Login failed";
            return false;
        }
        return true;
    }

    public function selectFolder($folder = 'INBOX') {
        $res = $this->sendCommand('SELECT "' . $folder . '"');
        if (!$this->isSuccess($res)) {
            $this->lastError = "Failed to select folder: $folder";
            return false;
        }
        return true;
    }

    public function searchUnseen() {
        $res = $this->sendCommand('SEARCH UNSEEN');
        $uids = [];
        foreach (explode("\r\n", $res) as $line) {
            if (strpos($line, '* SEARCH') === 0) {
                $parts = explode(' ', substr($line, 9));
                foreach ($parts as $p) {
                    if (is_numeric(trim($p))) {
                        $uids[] = (int)trim($p);
                    }
                }
            }
        }
        return $uids;
    }

    public function searchAllRecent($limit = 200) {
        $res = $this->sendCommand('SEARCH ALL');
        $uids = [];
        foreach (explode("\r\n", $res) as $line) {
            if (strpos($line, '* SEARCH') === 0) {
                $parts = explode(' ', substr($line, 9));
                foreach ($parts as $p) {
                    if (is_numeric(trim($p))) {
                        $uids[] = (int)trim($p);
                    }
                }
            }
        }
        rsort($uids);
        return array_slice($uids, 0, $limit);
    }

    public function fetchMessage($uid) {
        // Fetch raw RFC822 message to analyze headers and body
        $res = $this->sendCommand("FETCH $uid (BODY[])");
        
        // Find the start of the message content
        $msgStart = strpos($res, "\r\n") + 2;
        $msgEnd = strrpos($res, "\r\n)");
        
        if ($msgStart !== false && $msgEnd !== false) {
            return substr($res, $msgStart, $msgEnd - $msgStart);
        }
        
        return $res;
    }

    public function markAsRead($uid) {
        $this->sendCommand("STORE $uid +FLAGS (\\Seen)");
    }

    public function markAsDeleted($uid) {
        $this->sendCommand("STORE $uid +FLAGS (\\Deleted)");
    }

    public function expunge() {
        $this->sendCommand("EXPUNGE");
    }

    public function close() {
        if ($this->socket) {
            $this->sendCommand("LOGOUT");
            fclose($this->socket);
            $this->socket = null;
        }
    }

    public function findSentFolder() {
        $res = $this->sendCommand('LIST "" "*"');
        $folders = [];
        $fallbackSent = null;

        foreach (explode("\r\n", $res) as $line) {
            if (strpos($line, '* LIST') === 0) {
                // Parse the LIST response: * LIST (\HasNoChildren \Sent) "/" "Sent"
                if (preg_match('/^\*\s+LIST\s+\((.*?)\)\s+"(.*?)"\s+"?(.*?)"?$/i', $line, $m)) {
                    $flags = strtolower($m[1]);
                    $folderName = trim($m[3], '"');
                    
                    // The standard IMAP \Sent flag
                    if (strpos($flags, '\sent') !== false) {
                        return $folderName;
                    }
                    $folders[] = $folderName;
                }
            }
        }

        // Fallback name matching
        $commonNames = ['sent', 'sent items', 'sent messages', 'inbox.sent', '[gmail]/sent mail'];
        foreach ($folders as $f) {
            if (in_array(strtolower($f), $commonNames)) {
                return $f;
            }
        }

        // Deep fallback
        foreach ($folders as $f) {
            if (stripos($f, 'sent') !== false) {
                return $f;
            }
        }

        return 'Sent';
    }

    public function append($folder, $rawMessage, $flags = '(\\Seen)') {
        $length = strlen($rawMessage);
        $tag = 'A' . str_pad((string)$this->tagCount++, 4, '0', STR_PAD_LEFT);
        
        // Step 1: Send the APPEND command with literal length
        $cmd = "$tag APPEND \"$folder\" $flags {{$length}}\r\n";
        fwrite($this->socket, $cmd);
        
        // Wait for continuation request (+)
        $response = '';
        while (!feof($this->socket)) {
            $line = fgets($this->socket);
            $response .= $line;
            if (strpos($line, '+') === 0) {
                break; // Server is ready for the literal data
            }
            if (strpos($line, $tag . ' BAD') === 0 || strpos($line, $tag . ' NO') === 0) {
                $this->lastError = "Append command rejected: " . trim($line);
                return false;
            }
        }

        // Step 2: Send the raw message followed by CRLF
        fwrite($this->socket, $rawMessage . "\r\n");
        
        // Read final response
        $finalResponse = $this->getResponse($tag);
        if (!$this->isSuccess($finalResponse)) {
            $this->lastError = "Append failed: " . trim($finalResponse);
            return false;
        }

        return true;
    }

    private function sendCommand($command) {
        $tag = 'A' . str_pad((string)$this->tagCount++, 4, '0', STR_PAD_LEFT);
        fwrite($this->socket, "$tag $command\r\n");
        return $this->getResponse($tag);
    }

    private function getResponse($tag) {
        $response = '';
        while (!feof($this->socket)) {
            $line = fgets($this->socket);
            $response .= $line;
            if ($tag && strpos($line, $tag . ' ') === 0) {
                break;
            }
            if (!$tag && strpos($line, '* ') === 0) {
                break;
            }
        }
        return $response;
    }

    private function isSuccess($response) {
        $lines = explode("\r\n", trim($response));
        $lastLine = end($lines);
        return strpos($lastLine, ' OK') !== false;
    }
}
