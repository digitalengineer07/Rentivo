<?php
require_once "../db.php";
session_start();

if (!isset($_SESSION['admin'])) {
    header("Location: login.php");
    exit;
}

$success = "";
$error = "";

// Handle status update & remark
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_query'])) {
    if (!verifyCsrfToken($_POST['csrf'] ?? '')) {
        $error = "Security validation failed.";
    } else {
        $qid = (int) $_POST['query_id'];
        $status = $_POST['status'];
        $remark = trim($_POST['admin_remark'] ?? '');

        $stmt = mysqli_prepare($conn, "UPDATE queries SET status = ?, admin_remark = ? WHERE id = ?");
        mysqli_stmt_bind_param($stmt, "ssi", $status, $remark, $qid);
        if (mysqli_stmt_execute($stmt)) {
            $success = "Query status updated successfully.";
        } else {
            $error = "Failed to update query.";
        }
        mysqli_stmt_close($stmt);
    }
}

// Handle query deletion
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_query'])) {
    if (!verifyCsrfToken($_POST['csrf'] ?? '')) {
        $error = "Security validation failed.";
    } else {
        $qid = (int) $_POST['query_id'];
        
        // Fetch attachment to delete it from disk
        $q_stmt = mysqli_prepare($conn, "SELECT attachment FROM queries WHERE id = ?");
        mysqli_stmt_bind_param($q_stmt, "i", $qid);
        mysqli_stmt_execute($q_stmt);
        $q_res = mysqli_stmt_get_result($q_stmt);
        if ($q_row = mysqli_fetch_assoc($q_res)) {
            if (!empty($q_row['attachment'])) {
                $file_path = "../" . $q_row['attachment'];
                if (file_exists($file_path)) {
                    @unlink($file_path);
                }
            }
        }
        mysqli_stmt_close($q_stmt);

        $stmt = mysqli_prepare($conn, "DELETE FROM queries WHERE id = ?");
        mysqli_stmt_bind_param($stmt, "i", $qid);
        if (mysqli_stmt_execute($stmt)) {
            $success = "Query deleted successfully.";
        } else {
            $error = "Failed to delete query.";
        }
        mysqli_stmt_close($stmt);
    }
}

// Fetch all queries with resident names
$queries_res = mysqli_query($conn, "
    SELECT q.*, u.name as renter_name, u.room_no 
    FROM queries q 
    JOIN users u ON q.user_id = u.id 
    ORDER BY q.created_at DESC
");
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Support & Queries | MalikSync</title>
    <link rel="icon" type="image/png" href="../assets/img/favicon.png?v=maliksync">
    <link href="https://unpkg.com/boxicons@2.1.4/css/boxicons.min.css" rel="stylesheet">
    <link rel="stylesheet" href="../assets/css/admin-design-system.css?v=<?php echo time(); ?>">
    <style>
        @media (max-width: 768px) {
            .dashboard-grid-70 { display: flex; flex-direction: column; gap: 20px; }
            .query-card { padding: 20px; border-radius: 16px; }
            .query-card > div:first-child { flex-direction: column; gap: 15px; }
            .query-card h2 { font-size: 18px; }
            .query-action-form { grid-template-columns: 1fr !important; gap: 12px !important; }
            .query-action-form button { width: 100%; justify-content: center; }
        }
    </style>
<link rel="stylesheet" href="../assets/css/scrollbars.css?v=1">
</head>
<body>

<?php include "sidebar.php"; ?>

<main class="main">
    <?php include 'header.php'; ?>

    <div class="welcome animate-up">
        <h1>Manage Support Tickets</h1>
        <p>Respond to renter complaints and inquiries.</p>
    </div>

    <?php if($success): ?>
        <div style="padding: 16px; background: #DCFCE7; color: #166534; border-radius: 16px; margin-bottom: 24px;" class="animate-up">
            <i class='bx bx-check-circle'></i> <?php echo $success; ?>
        </div>
    <?php endif; ?>

    <div class="queries-container animate-up" style="animation-delay: 0.1s;">
        <?php if(mysqli_num_rows($queries_res) == 0): ?>
            <div class="panel" style="text-align: center; padding: 80px;">
                <i class='bx bx-coffee' style="font-size: 64px; color: var(--text-gray); opacity: 0.2;"></i>
                <p style="margin-top: 16px; color: var(--text-gray);">No support queries at the moment. Relax!</p>
            </div>
        <?php else: ?>
            <?php while($q = mysqli_fetch_assoc($queries_res)): 
                $border_color = $q['status'] == 'Resolved' ? '#10B981' : ($q['status'] == 'In Progress' ? '#3B82F6' : '#F59E0B');
                $status_clean = str_replace(' ', '-', $q['status']);
            ?>
                <div class="panel query-card" style="margin-bottom: 24px; padding: 0; border-radius: 16px; overflow: hidden; border-left: 4px solid <?php echo $border_color; ?>;">
                    <div style="padding: 24px; border-bottom: 1px solid var(--border); display: flex; justify-content: space-between; align-items: flex-start; gap: 16px;" class="query-header">
                        <div style="display: flex; gap: 16px; align-items: flex-start; min-width: 0;">
                            <div style="width: 48px; height: 48px; border-radius: 12px; background: rgba(98, 75, 255, 0.1); color: var(--primary-purple); display: flex; align-items: center; justify-content: center; font-size: 24px; flex-shrink: 0;">
                                <i class='bx <?php echo strpos(strtolower($q['category']), 'electricity') !== false ? 'bx-bulb' : (strpos(strtolower($q['category']), 'water') !== false ? 'bx-droplet' : 'bx-message-square-detail'); ?>'></i>
                            </div>
                            <div style="min-width: 0;">
                                <div style="display: flex; align-items: center; gap: 10px; margin-bottom: 6px; flex-wrap: wrap;">
                                    <span style="font-size: 10px; font-weight: 800; background: var(--bg-main); color: var(--text-gray); padding: 4px 10px; border-radius: 6px; letter-spacing: 0.5px; text-transform: uppercase;"><?php echo $q['category']; ?></span>
                                    <span style="font-size: 13px; font-weight: 600; color: var(--text-gray);"><i class='bx bx-time-five' style="vertical-align: middle; margin-top: -2px;"></i> <?php echo date('M d, Y \a\t h:i A', strtotime($q['created_at'])); ?></span>
                                </div>
                                <h2 style="font-size: 18px; font-weight: 800; color: var(--text-dark); margin: 0 0 4px 0;"><?php echo htmlspecialchars($q['subject']); ?></h2>
                                <p style="font-size: 14px; color: var(--primary-purple); font-weight: 600; margin: 0;">
                                    From: <?php echo htmlspecialchars($q['renter_name']); ?> (Room <?php echo $q['room_no']; ?>)
                                </p>
                            </div>
                        </div>
                        <div style="flex-shrink: 0;">
                            <span class="status-badge status-<?php echo $status_clean; ?>" style="background: <?php echo $q['status'] == 'Resolved' ? '#F0FDF4' : ($q['status'] == 'In Progress' ? '#EFF6FF' : '#FFF7ED'); ?>; color: <?php echo $border_color; ?>; padding: 6px 12px; border-radius: 8px; font-size: 12px; font-weight: 700; display: inline-flex; align-items: center; gap: 4px;">
                                <i class='bx <?php echo $q['status'] == 'Resolved' ? 'bx-check-circle' : ($q['status'] == 'In Progress' ? 'bx-loader-circle' : 'bx-time-five'); ?>'></i> <?php echo $q['status']; ?>
                            </span>
                        </div>
                    </div>

                    <div style="background: #FAFBFC; padding: 24px;">
                        <div style="background: var(--white); padding: 20px; border-radius: 12px; border: 1px solid var(--border); box-shadow: 0 2px 4px rgba(0,0,0,0.02);">
                            <p style="margin: 0; line-height: 1.6; color: var(--text-dark); font-size: 14px;"><?php echo nl2br(htmlspecialchars($q['message'])); ?></p>
                            <?php if(!empty($q['attachment'])): ?>
                                <div style="margin-top: 16px; padding-top: 16px; border-top: 1px solid #EDEDF5;">
                                    <a href="<?= s(document_link($q['attachment'],(int)$q['user_id'],'queries')) ?>" target="_blank" style="display: inline-flex; align-items: center; gap: 8px; font-size: 13px; font-weight: 600; color: #624BFF; background: rgba(98, 75, 255, 0.05); padding: 8px 16px; border-radius: 8px; text-decoration: none;">
                                        <i class='bx bx-image'></i> View Attached Image
                                    </a>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>

                    <form method="POST" class="query-action-form" style="padding: 20px 24px; display: grid; grid-template-columns: 200px 1fr auto; gap: 16px; align-items: end; border-top: 1px solid var(--border); background: var(--white);">
                        <input type="hidden" name="csrf" value="<?php echo getCsrfToken(); ?>">
                        <input type="hidden" name="query_id" value="<?php echo $q['id']; ?>">
                        <div>
                            <label style="display: block; font-size: 12px; font-weight: 700; margin-bottom: 8px; color: var(--text-dark);">Update Status</label>
                            <div style="position: relative;">
                                <select name="status" style="width: 100%; padding: 10px 16px; height: 44px; border-radius: 8px; border: 1px solid var(--border); background: var(--white); font-family: inherit; font-size: 13px; font-weight: 600; color: var(--text-dark); appearance: none; outline: none; cursor: pointer;">
                                    <option value="Pending" <?php echo $q['status'] == 'Pending' ? 'selected' : ''; ?>>Pending</option>
                                    <option value="In Progress" <?php echo $q['status'] == 'In Progress' ? 'selected' : ''; ?>>In Progress</option>
                                    <option value="Resolved" <?php echo $q['status'] == 'Resolved' ? 'selected' : ''; ?>>Resolved</option>
                                </select>
                                <i class='bx bx-chevron-down' style="position: absolute; right: 12px; top: 50%; transform: translateY(-50%); font-size: 18px; color: var(--text-gray); pointer-events: none;"></i>
                            </div>
                        </div>
                        <div>
                            <label style="display: block; font-size: 12px; font-weight: 700; margin-bottom: 8px; color: var(--text-dark);">Admin Response / Remark</label>
                            <input type="text" name="admin_remark" value="<?php echo htmlspecialchars($q['admin_remark'] ?? ''); ?>" style="width: 100%; border: 1px solid var(--border); border-radius: 8px; text-align: left; padding: 10px 16px; height: 44px; font-family: inherit; font-size: 13px; color: var(--text-dark); outline: none;" placeholder="Type your response here...">
                        </div>
                        <div style="display: flex; gap: 12px; height: 44px;">
                            <button type="submit" name="delete_query" class="btn-outline" style="height: 100%; padding: 0 16px; border-radius: 8px; font-weight: 600; font-size: 13px; display: flex; align-items: center; gap: 8px; justify-content: center; color: #EF4444; border-color: rgba(239, 68, 68, 0.3); background: rgba(239, 68, 68, 0.05);" onclick="return confirm('Are you sure you want to delete this query?');">
                                <i class='bx bx-trash' style="font-size: 16px;"></i>
                            </button>
                            <button type="submit" name="update_query" class="btn-primary" style="flex: 1; height: 100%; padding: 0 24px; border-radius: 8px; font-weight: 600; font-size: 13px; display: flex; align-items: center; gap: 8px; justify-content: center;">
                                <i class='bx bx-check-circle' style="font-size: 16px;"></i> Save Changes
                            </button>
                        </div>
                    </form>
                </div>
            <?php endwhile; ?>
        <?php endif; ?>
    </div>
</main>

<script>
    document.querySelector('.search-bar input')?.addEventListener('keyup', function(e) {
        let term = e.target.value.toLowerCase();
        let cards = document.querySelectorAll('.query-card');
        cards.forEach(card => {
            let text = card.innerText.toLowerCase();
            card.style.display = text.includes(term) ? '' : 'none';
        });
    });
</script>

</body>
</html>
