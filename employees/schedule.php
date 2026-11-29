<?php declare(strict_types=1);

$page_title = 'My Schedule';
require __DIR__ . '/../includes/bootstrap.php';
app_start_session();
require_auth();

require_once __DIR__ . '/../includes/scheduling.php';

global $pdo;

// Derive employee_id from session only — never from request parameter.
$requestedId = filter_input(INPUT_GET, 'employee_id', FILTER_VALIDATE_INT);
$sessionId   = (int) ($_SESSION['user_id'] ?? 0);

if ($requestedId !== null && $requestedId !== false && $requestedId !== $sessionId) {
    http_response_code(403);
    require __DIR__ . '/../includes/layout-header.php';
    ?>
<div class="form">
  <div class="page-header"><h1>Forbidden</h1></div>
  <div class="flash error">You may only view your own schedule.</div>
  <div class="actions">
    <a class="button button-primary" href="<?= url('index.php') ?>">Back to dashboard</a>
  </div>
</div>
<?php
    require __DIR__ . '/../includes/layout-footer.php';
    exit;
}

$employeeId = $sessionId;

$stmt = $pdo->prepare(
    'SELECT employee_code, first_name, last_name
     FROM employees WHERE employee_id = ?'
);
$stmt->execute([$employeeId]);
$employee = $stmt->fetch();

if (!$employee) {
    flash('error', 'Employee not found.');
    redirect(url('index.php'));
}

$startDate = trim($_GET['start_date'] ?? '');
if ($startDate === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDate)) {
    $startDate = date('Y-m-d');
}
$endDate = (new DateTime($startDate))->modify('+13 days')->format('Y-m-d');

$stmt = $pdo->prepare(
    'SELECT s.*, p.name AS post_name, t.name AS template_name
     FROM schedules s
     JOIN posts p ON s.post_id = p.id
     LEFT JOIN shift_templates t ON s.shift_template_id = t.id
     WHERE s.employee_id = ?
       AND s.work_date BETWEEN ? AND ?
       AND s.status != \'CANCELLED\'
     ORDER BY s.work_date ASC, s.planned_start ASC'
);
$stmt->execute([$employeeId, $startDate, $endDate]);
$segments = $stmt->fetchAll();

// Group by date
$segmentsByDate = [];
foreach ($segments as $seg) {
    $segmentsByDate[$seg['work_date']][] = $seg;
}

$days = [];
for ($i = 0; $i <= 13; $i++) {
    $d = (new DateTime($startDate))->modify("+$i days")->format('Y-m-d');
    $days[] = [
        'date' => $d,
        'label' => (new DateTime($startDate))->modify("+$i days")->format('M j'),
        'weekday' => (new DateTime($startDate))->modify("+$i days")->format('l'),
        'segments' => $segmentsByDate[$d] ?? [],
    ];
}

require __DIR__ . '/../includes/layout-header.php';
?>
<div class="page-header"><h1>My Schedule</h1></div>

<?= flash_display() ?>

<div class="form">
  <form method="get" action="" novalidate>
    <?= csrf_field() ?>

    <div class="field">
      <label for="start_date">View from date</label>
      <input type="date" id="start_date" name="start_date"
             value="<?= h($startDate) ?>">
    </div>

    <div class="actions">
      <button class="button button-primary" type="submit">View schedule</button>
    </div>
  </form>
</div>

<div class="form">
  <h3><?= h($employee['first_name'] . ' ' . $employee['last_name']) ?>
    &middot; <?= h($employee['employee_code']) ?></h3>
  <p class="small">Upcoming schedule segments (read-only). Multiple segments per day are shown in time order.</p>
</div>

<div class="table-wrap">
  <table>
    <thead>
      <tr>
        <th>Day / Date</th>
        <th>Post</th>
        <th>Shift / Segment</th>
        <th>Planned</th>
        <th>Hours</th>
        <th>Status</th>
      </tr>
    </thead>
    <tbody>
      <?php foreach ($days as $day): ?>
        <?php if (empty($day['segments'])): ?>
          <tr>
            <td><?= h($day['weekday']) ?> <?= h($day['label']) ?></td>
            <td colspan="5">No segments scheduled.</td>
          </tr>
        <?php else: ?>
          <?php foreach ($day['segments'] as $seg): ?>
            <?php
            $hours = schedule_compute_hours($seg['planned_start'], $seg['planned_end']);
            $isOvernight = $seg['planned_end'] <= $seg['planned_start'];
            $endDisplay = (new DateTime($seg['work_date']))->modify('+1 day')->format('Y-m-d');
            ?>
            <tr>
              <td><?= h($day['weekday']) ?> <?= h($day['label']) ?></td>
              <td><?= h($seg['post_name']) ?></td>
              <td>
                <?= h($seg['template_name'] ?? 'Reliever') ?>
                <?php if ($seg['segment_note']): ?>
                  <br><small class="note"><?= h($seg['segment_note']) ?></small>
                <?php endif; ?>
              </td>
              <td>
                <?= schedule_format_time($seg['planned_start']) ?> &ndash;
                <?= schedule_format_time($seg['planned_end']) ?>
                <?php if ($isOvernight): ?>
                  <br><small class="note">ends <?= h($endDisplay) ?></small>
                <?php endif; ?>
              </td>
              <td><?= number_format($hours, 2) ?> h</td>
              <td><span class="badge badge-<?= strtolower($seg['status']) ?>"><?= ucfirst($seg['status']) ?></span></td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      <?php endforeach; ?>
    </tbody>
  </table>
</div>

<?php require __DIR__ . '/../includes/layout-footer.php';