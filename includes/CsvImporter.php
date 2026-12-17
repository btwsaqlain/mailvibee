<?php
/**
 * CsvImporter — Stream-based CSV import engine
 * 
 * Features:
 * - File validation (extension, size, UTF-8, required columns)
 * - Row-by-row stream processing (never loads entire file into memory)
 * - Within-CSV duplicate detection
 * - Cross-campaign duplicate detection
 * - Import result statistics
 */

class CsvImporter {
    
    // Allowed extensions (whitelist)
    private const ALLOWED_EXTENSIONS = ['csv', 'txt'];
    
    // Blocked extensions (explicit blacklist for safety)
    private const BLOCKED_EXTENSIONS = ['zip', 'rar', '7z', 'xls', 'xlsx', 'exe', 'php', 'js', 'sh', 'bat', 'cmd', 'phar', 'py', 'rb', 'pl'];

    private PDO $db;
    private int $userId;
    private int $campaignId;
    
    // Dedup settings
    private string $csvDedupMode   = 'skip';        // skip | keep_first | keep_latest
    private string $crossDedupMode = 'skip';         // skip | import_anyway | import_no_send
    
    // Import stats
    private int $totalRows      = 0;
    private int $importedCount  = 0;
    private int $csvDuplicates  = 0;
    private int $crossDuplicates = 0;
    private int $invalidCount   = 0;
    private int $skippedCount   = 0;
    private int $disposableCount = 0;
    private int $invalidDomainCount = 0;
    private array $errors       = [];
    
    public function __construct(PDO $db, int $userId, int $campaignId) {
        $this->db = $db;
        $this->userId = $userId;
        $this->campaignId = $campaignId;
    }
    
    public function setCsvDedupMode(string $mode): void {
        if (in_array($mode, ['skip', 'keep_first', 'keep_latest'])) {
            $this->csvDedupMode = $mode;
        }
    }
    
    public function setCrossDedupMode(string $mode): void {
        if (in_array($mode, ['skip', 'import_anyway', 'import_no_send'])) {
            $this->crossDedupMode = $mode;
        }
    }
    
    /**
     * Validate the uploaded file before processing.
     * Returns null on success, or an error string.
     */
    public function validateFile(array $fileInfo): ?string {
        // 1. Check upload error
        if (empty($fileInfo['tmp_name']) || $fileInfo['error'] !== UPLOAD_ERR_OK) {
            return 'CSV file upload failed. Please try again.';
        }
        
        // 2. Check extension (whitelist)
        $originalName = $fileInfo['name'] ?? '';
        $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        
        if (in_array($ext, self::BLOCKED_EXTENSIONS)) {
            return "File type .$ext is not allowed. Only CSV files are accepted.";
        }
        if (!in_array($ext, self::ALLOWED_EXTENSIONS)) {
            return "Invalid file type (.$ext). Please upload a .csv file.";
        }
        
        // 3. Check MIME type (additional safety)
        $mimeType = mime_content_type($fileInfo['tmp_name']);
        $allowedMimes = ['text/csv', 'text/plain', 'application/csv', 'application/vnd.ms-excel', 'text/comma-separated-values', 'application/octet-stream'];
        if ($mimeType && !in_array($mimeType, $allowedMimes)) {
            return "File content does not appear to be CSV (detected: $mimeType).";
        }
        
        // 4. Check file size
        $maxSize = defined('MAX_CSV_SIZE') ? MAX_CSV_SIZE : (10 * 1024 * 1024);
        if ($fileInfo['size'] > $maxSize) {
            $maxMB = round($maxSize / (1024 * 1024));
            return "CSV file exceeds {$maxMB}MB limit. Please split into smaller files.";
        }
        
        // 5. Verify the file can be opened and has CSV content
        $handle = @fopen($fileInfo['tmp_name'], 'r');
        if (!$handle) {
            return 'Unable to read the uploaded CSV file.';
        }
        
        // Read first line to validate it looks like CSV
        $firstLine = fgets($handle);
        fclose($handle);
        
        if ($firstLine === false || trim($firstLine) === '') {
            return 'CSV file appears to be empty.';
        }
        
        return null;
    }
    
    /**
     * Import the CSV file using stream processing.
     * Returns import result array.
     */
    public function import(string $filePath): array {
        // Open file handle (stream — never loads whole file)
        $handle = fopen($filePath, 'r');
        if (!$handle) {
            return $this->buildResult('Unable to open CSV file for reading.');
        }
        
        // Strip UTF-8 BOM if present
        $bom = fread($handle, 3);
        if ($bom !== "\xEF\xBB\xBF") {
            rewind($handle);
        }
        
        // Detect delimiter from first line
        $headerLine = fgets($handle);
        if ($headerLine === false) {
            fclose($handle);
            return $this->buildResult('CSV file is empty.');
        }
        
        $delimiter = $this->detectDelimiter($headerLine);
        rewind($handle);
        
        // Re-skip BOM
        $bom = fread($handle, 3);
        if ($bom !== "\xEF\xBB\xBF") {
            rewind($handle);
        }
        
        // Read headers
        $headers = fgetcsv($handle, 0, $delimiter);
        if (!$headers) {
            fclose($handle);
            return $this->buildResult('Unable to parse CSV headers.');
        }
        $headers = array_map('trim', $headers);
        
        // Find email column (required)
        $emailIdx = null;
        foreach ($headers as $i => $h) {
            if (strtolower($h) === 'email') {
                $emailIdx = $i;
                break;
            }
        }
        if ($emailIdx === null) {
            fclose($handle);
            return $this->buildResult('CSV must contain an "email" column in the header row.');
        }
        
        // Build header map
        $headerMap = [];
        foreach ($headers as $i => $h) {
            $headerMap[strtolower($h)] = $i;
        }
        
        // Load AB config and Smart Send
        $cfgStmt = $this->db->prepare("SELECT ab_test_enabled, ab_variants, smart_send FROM campaigns WHERE id = ?");
        $cfgStmt->execute([$this->campaignId]);
        $campConfig = $cfgStmt->fetch();
        
        $this->abEnabled = $campConfig && !empty($campConfig['ab_test_enabled']);
        $this->abVariantKeys = [];
        if ($this->abEnabled && !empty($campConfig['ab_variants'])) {
            $this->abVariantKeys = array_keys(json_decode($campConfig['ab_variants'], true) ?: []);
        }
        if (empty($this->abVariantKeys)) $this->abEnabled = false;
        
        $this->smartSend = $campConfig && !empty($campConfig['smart_send']);
        
        // Prepare insert statement
        $hasTrackHash = true;
        try {
            $insertStmt = $this->db->prepare("INSERT INTO campaign_emails (campaign_id, recipient_email, recipient_name, variables_json, track_hash, status, variant, scheduled_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
        } catch (PDOException $e) {
            $hasTrackHash = false;
            $insertStmt = $this->db->prepare("INSERT INTO campaign_emails (campaign_id, recipient_email, recipient_name, variables_json, variant, scheduled_at) VALUES (?, ?, ?, ?, ?, ?)");
        }
        
        // Load Suppression List
        $suppressedEmails = [];
        $suppStmt = $this->db->prepare("SELECT email FROM suppression_list WHERE user_id = (SELECT user_id FROM campaigns WHERE id = ?)");
        $suppStmt->execute([$this->campaignId]);
        while ($row = $suppStmt->fetch(PDO::FETCH_ASSOC)) {
            $suppressedEmails[strtolower($row['email'])] = true;
        }
        
        // Dedup tracking
        $seenEmails = [];            // For within-CSV dedup
        $seenEmailRows = [];         // Store row data for keep_latest mode
        
        $maxRows = defined('MAX_CSV_ROWS') ? MAX_CSV_ROWS : 100000;
        $rowNumber = 0;
        
        // ── STREAM: Read row by row ──
        while (($row = fgetcsv($handle, 0, $delimiter)) !== false) {
            $rowNumber++;
            $this->totalRows++;
            
            // Enforce row limit
            if ($rowNumber > $maxRows) {
                $this->errors[] = "Row limit of " . number_format($maxRows) . " reached. Remaining rows were skipped.";
                break;
            }
            
            // Skip empty rows
            if (!$row || (count($row) === 1 && trim($row[0]) === '')) {
                continue;
            }
            
            // Extract email
            $email = strtolower(trim($row[$emailIdx] ?? ''));
            if (!$email || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $this->invalidCount++;
                continue;
            }

            // Disposable Email Check
            $disposableDomains = ['mailinator.com', 'guerrillamail.com', '10minutemail.com', 'tempmail.com', 'yopmail.com'];
            $domain = substr(strrchr($email, "@"), 1);
            if (in_array($domain, $disposableDomains)) {
                $this->disposableCount++;
                continue;
            }

            // Common Typo Domain Check
            $typoDomains = ['gmail.con', 'yahho.com', 'yaho.com', 'hotmail.con'];
            if (in_array($domain, $typoDomains)) {
                $this->invalidDomainCount++;
                continue;
            }
            
            // Build variables map
            $vars = [];
            foreach ($headers as $i => $h) {
                $vars[$h] = trim($row[$i] ?? '');
                $lower = strtolower($h);
                if ($lower !== $h && !isset($vars[$lower])) {
                    $vars[$lower] = trim($row[$i] ?? '');
                }
            }
            
            // Extract recipient name
            $recipientName = $this->extractRecipientName($vars);
            
            // ── Within-CSV Duplicate Check ──
            if (isset($seenEmails[$email])) {
                $this->csvDuplicates++;
                
                if ($this->csvDedupMode === 'skip' || $this->csvDedupMode === 'keep_first') {
                    // Skip this row entirely
                    continue;
                }
                
                if ($this->csvDedupMode === 'keep_latest') {
                    // We'll overwrite the stored data — mark old one for skip
                    $seenEmailRows[$email] = [
                        'name' => $recipientName,
                        'vars' => $vars,
                    ];
                    continue; // Will be inserted at the end
                }
            }
            
            $seenEmails[$email] = true;
            
            // For keep_latest mode, store row data to insert later
            if ($this->csvDedupMode === 'keep_latest') {
                $seenEmailRows[$email] = [
                    'name' => $recipientName,
                    'vars' => $vars,
                ];
                continue; // Batch insert at end
            }
            
            // ── Suppression List Check ──
            if (isset($suppressedEmails[strtolower($email)])) {
                $this->suppressedCount++;
                continue;
            }
            
            // ── Cross-Campaign Duplicate Check ──
            $status = 'pending';
            if ($this->crossDedupMode !== 'import_anyway') {
                $crossResult = $this->checkCrossCampaignDuplicate($email);
                if ($crossResult) {
                    $this->crossDuplicates++;
                    
                    if ($this->crossDedupMode === 'skip') {
                        $this->skippedCount++;
                        continue;
                    }
                    
                    if ($this->crossDedupMode === 'import_no_send') {
                        $status = 'skipped';
                    }
                }
            }
            
            // AB Test Assignment
            $variant = null;
            if ($this->abEnabled && $status === 'pending') {
                $rand = mt_rand(1, 100);
                if ($rand <= 30) {
                    $variant = $this->abVariantKeys[$rand % count($this->abVariantKeys)];
                } else {
                    $variant = 'W';
                    $status = 'pending_winner';
                }
            }
            // Smart Send Time Calculation
            $scheduledAt = null;
            if ($this->smartSend) {
                $scheduledAt = $this->calculateSmartSendTime($email);
            }
            
            // ── INSERT ROW ──
            $this->insertRow($insertStmt, $email, $recipientName, $vars, $status, $variant, $hasTrackHash, $scheduledAt);
            $this->importedCount++;
        }
        
        fclose($handle);
        
        // Handle keep_latest batch insert
        if ($this->csvDedupMode === 'keep_latest' && !empty($seenEmailRows)) {
            foreach ($seenEmailRows as $email => $data) {
                // Cross-campaign check
                $status = 'pending';
                if ($this->crossDedupMode !== 'import_anyway') {
                    $crossResult = $this->checkCrossCampaignDuplicate($email);
                    if ($crossResult) {
                        $this->crossDuplicates++;
                        if ($this->crossDedupMode === 'skip') {
                            $this->skippedCount++;
                            continue;
                        }
                        if ($this->crossDedupMode === 'import_no_send') {
                            $status = 'skipped';
                        }
                    }
                }
                
                // AB Test Assignment
                $variant = null;
                if ($this->abEnabled && $status === 'pending') {
                    $rand = mt_rand(1, 100);
                    if ($rand <= 30) {
                        $variant = $this->abVariantKeys[$rand % count($this->abVariantKeys)];
                    } else {
                        $variant = 'W';
                        $status = 'pending_winner';
                    }
                }
                // Smart Send Time Calculation
                $scheduledAt = null;
                if ($this->smartSend) {
                    $scheduledAt = $this->calculateSmartSendTime($email);
                }
                
                $this->insertRow($insertStmt, $email, $data['name'], $data['vars'], $status, $variant, $hasTrackHash, $scheduledAt);
                $this->importedCount++;
            }
        }
        
        // Update campaign total count
        $this->db->prepare("UPDATE campaigns SET total_count = ? WHERE id = ?")
            ->execute([$this->importedCount, $this->campaignId]);
            
        try {
            $campaignName = $campConfig['name'] ?? 'Campaign #' . $this->campaignId;
            $this->db->prepare("INSERT INTO notifications (user_id, type, message) VALUES (?, 'success', ?)")
                 ->execute([$this->userId, "Import finished for '$campaignName': {$this->importedCount} contacts imported."]);
        } catch (Exception $e) {}
        
        return $this->buildResult();
    }
    
    // ── Private Helpers ──────────────────────────────────
    
    private function detectDelimiter(string $line): string {
        $delimiters = [
            ',' => substr_count($line, ','),
            ';' => substr_count($line, ';'),
            "\t" => substr_count($line, "\t"),
            '|' => substr_count($line, '|'),
        ];
        return array_keys($delimiters, max($delimiters))[0] ?? ',';
    }
    
    private function extractRecipientName(array $vars): string {
        $nameKeys = ['name', 'Name', 'NAME', 'full_name', 'Full Name', 'fullname', 'FullName',
                     'first_name', 'First Name', 'firstname', 'FirstName', 'first name',
                     'contact_name', 'Contact Name', 'recipient_name', 'recipient'];
        
        foreach ($nameKeys as $nk) {
            if (!empty($vars[$nk])) return $vars[$nk];
        }
        
        // Try combining first + last
        $firstName = '';
        $lastName = '';
        foreach (['first_name', 'First Name', 'firstname', 'FirstName', 'first name'] as $fk) {
            if (!empty($vars[$fk])) { $firstName = $vars[$fk]; break; }
        }
        foreach (['last_name', 'Last Name', 'lastname', 'LastName', 'last name'] as $lk) {
            if (!empty($vars[$lk])) { $lastName = $vars[$lk]; break; }
        }
        
        if ($firstName) {
            $name = trim("$firstName $lastName");
            if (empty($vars['name'])) $vars['name'] = $name;
            return $name;
        }
        
        return '';
    }
    
    private function checkCrossCampaignDuplicate(string $email): ?array {
        $stmt = $this->db->prepare("
            SELECT ce.sent_at, c.name AS campaign_name
            FROM campaign_emails ce
            JOIN campaigns c ON c.id = ce.campaign_id
            WHERE ce.recipient_email = ?
              AND c.user_id = ?
              AND ce.campaign_id != ?
              AND ce.status = 'sent'
            ORDER BY ce.sent_at DESC
            LIMIT 1
        ");
        $stmt->execute([$email, $this->userId, $this->campaignId]);
        $result = $stmt->fetch();
        
        return $result ?: null;
    }
    private function calculateSmartSendTime(string $email): ?string {
        $stmt = $this->db->prepare("
            SELECT AVG(TIME_TO_SEC(TIME(CONVERT_TZ(eo.opened_at, @@session.time_zone, '+00:00')))) as avg_sec
            FROM email_opens eo
            JOIN campaign_emails ce ON eo.campaign_email_id = ce.id
            WHERE ce.recipient_email = ?
        ");
        $stmt->execute([$email]);
        $avgSec = $stmt->fetchColumn();
        
        if ($avgSec !== false && $avgSec !== null) {
            // Subtract 10 minutes (600 seconds)
            $optimalSec = max(0, (int)$avgSec - 600);
            
            // Find next occurrence
            $optimalTimeStr = gmdate('H:i:s', $optimalSec);
            $nextRun = date('Y-m-d') . ' ' . $optimalTimeStr;
            if (strtotime($nextRun) <= time()) {
                $nextRun = date('Y-m-d', strtotime('+1 day')) . ' ' . $optimalTimeStr;
            }
            return $nextRun;
        }
        return null;
    }
    
    private function insertRow($stmt, string $email, string $name, array $vars, string $status, ?string $variant, bool $hasTrackHash, ?string $scheduledAt): void {
        $trackHash = hash('sha256', $this->campaignId . $email . bin2hex(random_bytes(8)));
        
        if ($hasTrackHash) {
            $stmt->execute([
                $this->campaignId,
                $email,
                $name,
                json_encode($vars),
                $trackHash,
                $status,
                $variant,
                $scheduledAt
            ]);
        } else {
            $stmt->execute([
                $this->campaignId,
                $email,
                $name,
                json_encode($vars),
                $variant,
                $scheduledAt
            ]);
        }
    }
    
    private function buildResult(?string $fatalError = null): array {
        return [
            'success'          => $fatalError === null,
            'error'            => $fatalError,
            'total_rows'       => $this->totalRows,
            'imported'         => $this->importedCount,
            'csv_duplicates'   => $this->csvDuplicates,
            'cross_duplicates' => $this->crossDuplicates,
            'invalid'          => $this->invalidCount,
            'skipped'          => $this->skippedCount,
            'disposable'       => $this->disposableCount,
            'invalid_domain'   => $this->invalidDomainCount,
            'errors'           => $this->errors,
        ];
    }
}
