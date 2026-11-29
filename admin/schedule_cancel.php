<?php declare(strict_types=1);

require __DIR__ . '/../includes/bootstrap.php';
app_start_session();
require_schedule_management();

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !csrf_valid()) {
    flash('error', 'Invalid request.');
    redirect(url('admin/scheduling.php'));
}

global $pdo;

$id = filter_input(INPUT_POST, 'id', FILTER_VALIDATE_INT);
if ($id === null || $id === false) {
    flash('error', 'Invalid segment ID.');
    redirect(url('admin/scheduling.php'));
}

$stmt = $pdo->prepare('SELECT id FROM schedules WHERE id = ? AND status != \'CANCELLED\'');
$stmt->execute([(int) $id]);
if (!$stmt->fetch()) {
    flash('error', 'Segment not found or already cancelled.');
    redirect(url('admin/scheduling.php'));
}

try {
    $stmt = $pdo->prepare(
        'UPDATE schedules SET status = \'CANCELLED\', updated_at = CURRENT_TIMESTAMP WHERE id = ?'
    );
    $stmt->execute([(int) $id]);
    flash('success', 'Segment cancelled.');
} catch (PDOException $e) {
    flash('error', 'Could not cancel the segment.');
}

redirect(url('admin/scheduling.php'));