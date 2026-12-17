<?php
// File: includes/BackupManager.php
// Provides methods to create backups of key data and attachments.

class BackupManager {
    private $db;
    private $backupDir;
    private $userId;

    public function __construct(PDO $db, int $userId) {
        if ($userId < 1 || $userId !== siteAdminId()) throw new RuntimeException('Administrator required.');
        $this->db = $db;
        $this->userId = $userId;
        // Store backups under a dedicated folder per user.
        $this->backupDir = __DIR__ . '/../backups/' . $userId;
        if (!is_dir($this->backupDir)) {
            mkdir($this->backupDir, 0700, true);
        }
    }

    /**
     * Create a backup zip containing selected tables and the uploads directory.
     * @param string $type Identifier for the backup type (daily, weekly, monthly)
     * @return array Information about the generated backup
     */
    public function runBackup(string $type = 'daily'): array {
        $timestamp = date('Ymd_His');
        $zipName = "backup_{$type}_{$timestamp}_" . bin2hex(random_bytes(12)) . ".zip";
        $zipPath = $this->backupDir . '/' . $zipName;
        $zip = new ZipArchive();
        if ($zip->open($zipPath, ZipArchive::CREATE) !== true) {
            throw new RuntimeException('Failed to create backup zip');
        }

        // 1. Export essential tables to SQL dump strings.
        $tables = [
            'users',
            'smtp_accounts',
            'email_templates',
            'campaigns',
            'campaign_steps',
            'campaign_emails',
            'campaign_email_steps',
            'sent_emails_log',
            'suppression_list',
            'inbox_messages',
            'login_attempts',
            'notifications',
            'backups'
        ];
        foreach ($tables as $table) {
            $sql = $this->dumpTable($table);
            $zip->addFromString("sql/{$table}.sql", $sql);
        }

        // 2. Add user uploads (attachments) if present.
        $uploadDir = __DIR__ . '/../uploads';
        if (is_dir($uploadDir)) {
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($uploadDir, FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                /** @var SplFileInfo $file */
                if ($file->isLink() || !$file->isFile()) continue;
                $relativePath = 'uploads/' . str_replace('\\', '/', substr($file->getPathname(), strlen($uploadDir) + 1));
                $zip->addFile($file->getRealPath(), $relativePath);
            }
        }

        if (!$zip->close()) throw new RuntimeException('Archive could not be saved.');
        $size = filesize($zipPath);

        // 3. Record backup metadata in DB.
        $stmt = $this->db->prepare("INSERT INTO backups (user_id, type, status, file_path, size_bytes) VALUES (?,?,?,?,?)");
        $stmt->execute([$this->userId, $type, 'completed', $zipPath, $size]);
        $backupId = $this->db->lastInsertId();

        return [
            'id' => $backupId,
            'type' => $type,
            'file_path' => $zipPath,
            'size_bytes' => $size,
            'created_at' => date('Y-m-d H:i:s')
        ];
    }

    /**
     * Dump a table to a CREATE + INSERT SQL string.
     */
    private function dumpTable(string $table): string {
        $stmt = $this->db->query("SHOW CREATE TABLE `$table`");
        $create = $stmt->fetch(PDO::FETCH_ASSOC)['Create Table'] ?? '';
        $sql = $create . ";\n\n";
        $rows = $this->db->query("SELECT * FROM `$table`")->fetchAll(PDO::FETCH_ASSOC);
        if ($rows) {
            $cols = array_map(function($c){return "`$c`";}, array_keys($rows[0]));
            $colList = implode(', ', $cols);
            foreach ($rows as $row) {
                $values = array_map(function($v){
                    if ($v === null) return 'NULL';
                    return $this->db->quote($v);
                }, array_values($row));
                $sql .= "INSERT INTO `$table` ($colList) VALUES (" . implode(', ', $values) . ");\n";
            }
        }
        return $sql;
    }
}
?>
