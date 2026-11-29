<?php declare(strict_types=1);

$page_title = 'Scheduling';
require __DIR__ . '/../includes/bootstrap.php';
app_start_session();
require_schedule_management();

require_once __DIR__ . '/../includes/scheduling.php';

global $pdo;

$guardId = filter_input(INPUT_GET, 'guard_id', FILTER_VALIDATE_INT);
$postId  = filter_input(INPUT_GET, 'post_id', FILTER_VALIDATE_INT);
$startDate = trim($_GET['start_date'] ?? '');
if ($startDate === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDate)) {
    $startDate = date('Y-m-d', strtotime('monday this week'));
}

$weekStart = new DateTime($startDate);
$weekStart->modify('monday this week');
$weekStartStr = $weekStart->format('Y-m-d');
$weekEndStr = (clone $weekStart)->modify('+6 days')->format('Y-m-d');

$guards = $pdo->query(
    'SELECT e.employee_id, e.employee_code, e.first_name, e.last_name
     FROM employees e
     JOIN roles r ON e.role_id = r.role_id
     WHERE e.employment_status = \'active\'
       AND r.role_name = \'Employee\'
     ORDER BY e.employee_code'
)->fetchAll();

$posts = $pdo->query(
    'SELECT id, name, site_location FROM posts WHERE active = 1 ORDER BY name'
)->fetchAll();

$sql = '
    SELECT s.*, e.employee_code, e.first_name, e.last_name,
           p.name AS post_name, t.name AS template_name
    FROM schedules s
    JOIN employees e ON s.employee_id = e.employee_id
    JOIN posts p ON s.post_id = p.id
    LEFT JOIN shift_templates t ON s.shift_template_id = t.id
    WHERE s.work_date BETWEEN ? AND ?
';
$params = [$weekStartStr, $weekEndStr];

if ($guardId !== null && $guardId !== false) {
    $sql .= ' AND s.employee_id = ?';
    $params[] = $guardId;
}
if ($postId !== null && $postId !== false) {
    $sql .= ' AND s.post_id = ?';
    $params[] = $postId;
}
$sql .= ' ORDER BY s.work_date ASC, s.planned_start ASC';

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$allSegments = $stmt->fetchAll();

$segmentsByDate = [];
foreach ($allSegments as $seg) {
    $segmentsByDate[$seg['work_date']][] = $seg;
}

$weekDays = [];
for ($i = 0; $i < 7; $i++) {
    $d = (clone $weekStart)->modify("+$i days")->format('Y-m-d');
    $weekDays[] = [
        'date' => $d,
        'label' => (clone $weekStart)->modify("+$i days")->format('M j'),
        'weekday' => (clone $weekStart)->modify("+$i days")->format('l'),
        'segments' => $segmentsByDate[$d] ?? [],
    ];
}

require __DIR__ . '/../includes/layout-header.php';
?>
<div class="page-header"><h1>Scheduling</h1></div>

<?= flash_display() ?>

<div class="form">
  <form method="get" action="" novalidate>
    <?= csrf_field() ?>

    <div class="field">
      <label for="guard_id">Guard</label>
      <select id="guard_id" name="guard_id">
        <option value="">All guards</option>
        <?php foreach ($guards as $g): ?>
          <option value="<?= (int) $g['employee_id'] ?>" <?= $guardId !== null && (int) $guardId === (int) $g['employee_id'] ? 'selected' : '' ?>>
            <?= h($g['employee_code']) ?> &mdash; <?= h($g['first_name'] . ' ' . $g['last_name']) ?>
          </option>
        <?php endforeach; ?>
      </select>
    </div>

    <div class="field">
      <label for="post_id">Post</label>
      <select id="post_id" name="post_id">
        <option value="">All posts</option>
        <?php foreach ($posts as $p): ?>
          <option value="<?= (int) $p['id'] ?>" <?= $postId !== null && (int) $postId === (int) $p['id'] ? 'selected' : '' ?>>
            <?= h($p['name']) ?>
          </option>
        <?php endforeach; ?>
      </select>
    </div>

    <div class="field">
      <label for="start_date">Week starting</label>
      <input type="date" id="start_date" name="start_date"
             value="<?= h($weekStartStr) ?>">
    </div>

    <div class="actions">
      <button class="button button-primary" type="submit">View week</button>
      <a class="button button-secondary" href="<?= url('admin/schedule_create.php') ?>">+ Create segment</a>
    </div>
  </form>
</div>

<div class="table-wrap">
  <table>
    <thead>
      <tr>
        <th>Day / Date</th>
        <th>Guard</th>
        <th>Post</th>
        <th>Shift / Segment</th>
        <th>Planned</th>
        <th>Hours</th>
        <th>Status</th>
        <th style="width: 160px;">Action</th>
      </tr>
    </thead>
    <tbody>
      <?php foreach ($weekDays as $day): ?>
        <?php if (empty($day['segments'])): ?>
          <tr>
            <td><?= h($day['weekday']) ?> <?= h($day['label']) ?></td>
            <td colspan="7">No segments scheduled.</td>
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
              <td><?= h($seg['employee_code']) ?> &mdash; <?= h($seg['first_name'] . ' ' . $seg['last_name']) ?></td>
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
              <td>
                <a class="button-link" href="schedule_edit.php?id=<?= (int) $seg['id'] ?>">Edit</a>
                <form action="schedule_cancel.php" method="post" style="display:inline">
                  <?= csrf_field() ?>
                  <input type="hidden" name="id" value="<?= (int) $seg['id'] ?>">
                  <button class="button button-danger" type="submit"
                          onclick="return confirm('Cancel this segment?')">Cancel</button>
                </form>
              </td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      <?php endforeach; ?>
    </tbody>
  </table>
</div>

<div class="actions" style="margin-top: 1rem;">
  <a class="button-link" href="scheduling.php?start_date=<?= h((clone $weekStart)->modify('-7 days')->format('Y-m-d')) ?>">&larr; Previous week</a>
  <a class="button-link" href="scheduling.php?start_date=<?= h((clone $weekStart)->modify('+7 days')->format('Y-m-d')) ?>">Next week &rarr;</a>
</div>

<?php require __DIR__ . '/../includes/layout-footer.php';