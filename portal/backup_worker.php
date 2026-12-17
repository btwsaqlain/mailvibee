<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
// File: portal/backup_worker.php
// Expected to run via CLI/Cron daily.
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/BackupManager.php';

$db = Database::connect();
echo "Starting backup worker...\n";

// The archive contains the entire installation.
if (!siteAdminId()) exit("Set MAILVIBEE_ADMIN_ID before scheduling backups.\n");
$stmt = $db->prepare('SELECT id FROM users WHERE id = ?');
$stmt->execute([siteAdminId()]);
$users = $stmt->fetchAll(PDO::FETCH_ASSOC);
if (!$users) exit("Configured administrator does not exist.\n");
foreach ($users as $u) {
    $uid = $u['id'];
    $bm = new BackupManager($db, $uid);
    
    // Check last daily backup
    $stmt = $db->prepare("SELECT created_at FROM backups WHERE user_id = ? AND type = 'daily' ORDER BY id DESC LIMIT 1");
    $stmt->execute([$uid]);
    $lastDaily = $stmt->fetchColumn();
    
    $needsDaily = !$lastDaily || (strtotime($lastDaily) < strtotime('-24 hours'));
    
    if ($needsDaily) {
        echo "Running daily backup for user $uid...\n";
        try {
            $bm->runBackup('daily');
        } catch (Exception $e) {
            echo "Backup failed: " . $e->getMessage() . "\n";
        }
    }

    // Weekly
    $stmt = $db->prepare("SELECT created_at FROM backups WHERE user_id = ? AND type = 'weekly' ORDER BY id DESC LIMIT 1");
    $stmt->execute([$uid]);
    $lastWeekly = $stmt->fetchColumn();
    $needsWeekly = !$lastWeekly || (strtotime($lastWeekly) < strtotime('-7 days'));
    
    if ($needsWeekly) {
        echo "Running weekly backup for user $uid...\n";
        try {
            $bm->runBackup('weekly');
        } catch (Exception $e) {}
    }

    // Monthly
    $stmt = $db->prepare("SELECT created_at FROM backups WHERE user_id = ? AND type = 'monthly' ORDER BY id DESC LIMIT 1");
    $stmt->execute([$uid]);
    $lastMonthly = $stmt->fetchColumn();
    $needsMonthly = !$lastMonthly || (strtotime($lastMonthly) < strtotime('-30 days'));
    
    if ($needsMonthly) {
        echo "Running monthly backup for user $uid...\n";
        try {
            $bm->runBackup('monthly');
        } catch (Exception $e) {}
    }
    
    // Cleanup old backups (keep last 7 daily, 4 weekly, 12 monthly)
    cleanupOldBackups($db, $uid, 'daily', 7);
    cleanupOldBackups($db, $uid, 'weekly', 4);
    cleanupOldBackups($db, $uid, 'monthly', 12);
}

function cleanupOldBackups($db, $uid, $type, $keep) {
    $stmt = $db->prepare("SELECT id, file_path FROM backups WHERE user_id = ? AND type = ? ORDER BY id DESC");
    $stmt->execute([$uid, $type]);
    $backups = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    if (count($backups) > $keep) {
        $toDelete = array_slice($backups, $keep);
        foreach ($toDelete as $del) {
            if (file_exists($del['file_path'])) {
                unlink($del['file_path']);
            }
            $db->prepare("DELETE FROM backups WHERE id = ?")->execute([$del['id']]);
        }
    }
}
echo "Backup worker finished.\n";
