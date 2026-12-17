<?php
/**
 * Export Campaign Analytics to CSV
 */
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db.php';

if (!isset($_SESSION['user_id'])) {
    die("Unauthorized");
}

$uid = $_SESSION['user_id'];
$campaignId = $_GET['id'] ?? null;
$stepFilter = $_GET['step'] ?? 'all';
$statusFilter = $_GET['status'] ?? 'all';

if (!$campaignId) {
    die("Missing campaign ID");
}

try {
    $db = Database::connect();
    
    // Verify ownership
    $stmt = $db->prepare("SELECT name FROM campaigns WHERE id = ? AND user_id = ?");
    $stmt->execute([$campaignId, $uid]);
    $campaign = $stmt->fetch();
    
    if (!$campaign) {
        die("Campaign not found or unauthorized");
    }
    
    $query = "
        SELECT 
            ces.id as step_record_id,
            cs.step_number,
            ce.recipient_name,
            ce.recipient_email,
            sa.email as sender_email,
            ces.status as step_status,
            ces.bounce_type as step_bounce_type,
            ces.sent_at as step_sent_at,
            ce.opened_at,
            ce.open_count,
            ce.click_count,
            ce.is_replied,
            ce.status as global_status,
            ce.bounce_type as global_bounce_type
        FROM campaign_email_steps ces
        JOIN campaign_emails ce ON ces.campaign_email_id = ce.id
        JOIN campaign_steps cs ON ces.campaign_step_id = cs.id
        LEFT JOIN smtp_accounts sa ON ce.smtp_account_id = sa.id
        WHERE ce.campaign_id = ?
    ";
    
    $params = [$campaignId];
    
    if ($stepFilter !== 'all') {
        $query .= " AND cs.step_number = ?";
        $params[] = (int)$stepFilter;
    }
    
    $query .= " ORDER BY ces.id ASC";
    
    $db->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
    
    $stmt = $db->prepare($query);
    $stmt->execute($params);
    
    $filename = "Campaign_" . preg_replace('/[^a-zA-Z0-9]/', '_', $campaign['name']) . "_Analytics_" . date('Ymd_His') . ".csv";
    
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    
    $output = fopen('php://output', 'w');
    
    // CSV Headers
    fputcsv($output, [
        'Step',
        'Recipient Name',
        'Recipient Email',
        'Sent From Email',
        'Calculated Status',
        'Sent At',
        'Opened At',
        'Total Opens',
        'Total Clicks'
    ]);
    
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        // Calculate composite status
        $calcStatus = 'Unknown';
        
        if ($row['is_replied']) {
            $calcStatus = 'Replied';
        } elseif (!empty($row['step_bounce_type']) || !empty($row['global_bounce_type']) || $row['step_status'] === 'failed' || $row['global_status'] === 'failed') {
            $calcStatus = 'Failed/Bounced';
            if ($row['step_bounce_type']) $calcStatus = 'Bounced (' . $row['step_bounce_type'] . ')';
            elseif ($row['global_bounce_type']) $calcStatus = 'Bounced (' . $row['global_bounce_type'] . ')';
            else $calcStatus = 'Failed';
        } elseif ($row['click_count'] > 0) {
            $calcStatus = 'Clicked';
        } elseif ($row['open_count'] > 0) {
            $calcStatus = 'Opened';
        } elseif ($row['step_status'] === 'sent') {
            $calcStatus = 'Sent';
        } elseif ($row['step_status'] === 'sending') {
            $calcStatus = 'Sending';
        } elseif ($row['step_status'] === 'skipped') {
            $calcStatus = 'Skipped';
        } elseif ($row['step_status'] === 'pending' || $row['step_status'] === 'retry') {
            $calcStatus = 'Pending';
        }
        
        // Filter by status if requested
        if ($statusFilter !== 'all') {
            $filterMatch = false;
            switch ($statusFilter) {
                case 'pending':
                    if ($row['step_status'] === 'pending' || $row['step_status'] === 'retry') $filterMatch = true;
                    break;
                case 'sent':
                    if ($row['step_status'] === 'sent') $filterMatch = true;
                    break;
                case 'opened':
                    if ($row['open_count'] > 0) $filterMatch = true;
                    break;
                case 'clicked':
                    if ($row['click_count'] > 0) $filterMatch = true;
                    break;
                case 'replied':
                    if (!empty($row['is_replied'])) $filterMatch = true;
                    break;
                case 'bounced':
                    if (!empty($row['step_bounce_type']) || !empty($row['global_bounce_type'])) $filterMatch = true;
                    break;
                case 'failed':
                    if ($row['step_status'] === 'failed' || $row['global_status'] === 'failed' || !empty($row['step_bounce_type']) || !empty($row['global_bounce_type'])) $filterMatch = true;
                    break;
            }
            if (!$filterMatch) continue;
        }
        
        fputcsv($output, [
            'Step ' . $row['step_number'],
            $row['recipient_name'],
            $row['recipient_email'],
            $row['sender_email'] ?: 'Not Assigned',
            $calcStatus,
            $row['step_sent_at'] ?: 'N/A',
            $row['opened_at'] ?: 'N/A',
            $row['open_count'],
            $row['click_count']
        ]);
    }
    
    fclose($output);
    exit;

} catch (Exception $e) {
    die("Error exporting analytics: " . $e->getMessage());
}
