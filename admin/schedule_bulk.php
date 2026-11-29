<?php declare(strict_types=1);

$page_title = 'Bulk Assign Segments';
require __DIR__ . '/../includes/bootstrap.php';
app_start_session();
require_schedule_management();

require_once __DIR__ . '/../includes/scheduling.php';

global $pdo;

$guards = $pdo->query(
    'SELECT e.employee_id, e.employee_code, e.first_name, e.last_name
     FROM employees e
     JOIN roles r ON e.role_id = r.role_id
     WHERE e.employment_status = \'active\'
       AND r.role_name = \'Employee\'
     ORDER BY e.employee_code'
)->fetchAll();

$posts = $pdo->query('SELECT id, name FROM posts WHERE active = 1 ORDER BY name')->fetchAll();

$templates = $pdo->query('SELECT id, name, type, start_time, end_time FROM shift_templates WHERE active = 1 ORDER BY name')->fetchAll();

$errors = [];
$values = [
    'employee_id'     => '',
    'post_id'         => '',
    'shift_template_id' => '',
    'start_date'      => date('Y-m-d'),
    'end_date'        => '',
    'planned_start'   => '',
    'planned_end'     => '',
    'segment_note'    => '',
];

$skipped = [];
$created = 0;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid()) {
        $errors[] = 'Invalid request. Please resubmit the form.';
    } else {
        $values = [
            'employee_id'     => trim($_POST['employee_id'] ?? ''),
            'post_id'         => trim($_POST['post_id'] ?? ''),
            'shift_template_id' => trim($_POST['shift_template_id'] ?? ''),
            'start_date'      => trim($_POST['start_date'] ?? ''),
            'end_date'        => trim($_POST['end_date'] ?? ''),
            'planned_start'   => trim($_POST['planned_start'] ?? ''),
            'planned_end'     => trim($_POST['planned_end'] ?? ''),
            'segment_note'    => trim($_POST['segment_note'] ?? ''),
        ];

        if ($values['employee_id'] === '') { $errors[] = 'Please select a guard.'; }
        if ($values['post_id'] === '') { $errors[] = 'Please select a post.'; }
        if ($values['start_date'] === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $values['start_date'])) {
            $errors[] = 'Please enter a valid start date.';
        }
        if ($values['end_date'] === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $values['end_date'])) {
            $errors[] = 'Please enter a valid end date.';
        }
        if ($values['planned_start'] === '' || !preg_match('/^\d{2}:\d{2}$/', $values['planned_start'])) {
            $errors[] = 'Please enter a valid start time.';
        }
        if ($values['planned_end'] === '' || !preg_match('/^\d{2}:\d{2}$/', $values['planned_end'])) {
            $errors[] = 'Please enter a valid end time.';
        }

        if (empty($errors) && $values['end_date'] < $values['start_date']) {
            $errors[] = 'End date must be on or after the start date.';
        }

        if (empty($errors)) {
            $plannedHours = schedule_compute_hours($values['planned_start'], $values['planned_end']);

            $empId = (int) $values['employee_id'];
            $start = new DateTime($values['start_date']);
            $end = new DateTime($values['end_date']);
            $interval = new DateInterval('P1D');
            $period = new DatePeriod($start, $interval, $end->modify('+1 day'));

            try {
                $pdo->beginTransaction();
                $insert = $pdo->prepare(
                    'INSERT INTO schedules
                         (employee_id, post_id, shift_template_id, work_date,
                          planned_start, planned_end, planned_hours, segment_note,
                          status, created_by, created_at, updated_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, \'SCHEDULED\', ?, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)'
                );

                foreach ($period as $date) {
                    $d = $date->format('Y-m-d');
                    $conflict = schedule_find_overlap(
                        $pdo, $empId, $d,
                        $values['planned_start'], $values['planned_end']
                    );
                    if ($conflict) {
                        $skipped[] = [
                            'date' => $d,
                            'conflict' => $conflict,
                        ];
                        continue;
                    }
                    $insert->execute([
                        $empId,
                        (int) $values['post_id'],
                        $values['shift_template_id'] === '' ? null : (int) $values['shift_template_id'],
                        $d,
                        $values['planned_start'],
                        $values['planned_end'],
                        $plannedHours,
                        $values['segment_note'] === '' ? null : $values['segment_note'],
                        (int) $_SESSION['user_id'],
                    ]);
                    $created++;
                }
                $pdo->commit();

                if ($created > 0) {
                    flash('success', "$created segment(s) created.");
                }
                if (!empty($skipped)) {
                    flash('warning', count($skipped) . ' date(s) skipped due to overlap.');
                }
                redirect(url('admin/scheduling.php'));
            } catch (PDOException $e) {
                $pdo->rollBack();
                $errors[] = 'Could not create segments. Please try again.';
            }
        }
    }
}

require __DIR__ . '/../includes/layout-header.php';
?>
<div class="page-header"><h1>Bulk Assign Segments</h1></div>

<?= flash_display() ?>

<div class="form">
  <?php foreach ($errors as $error): ?>
    <div class="flash error"><?= h($error) ?></div>
  <?php endforeach; ?>

  <?php if (!empty($skipped)): ?>
    <div class="flash error">
      <strong>Skipped due to overlap:</strong>
      <ul>
        <?php foreach ($skipped as $s): ?>
          <li>
            <?= h($s['date']) ?> &mdash;
            overlaps existing segment for
            <?= h($s['conflict']['employee_code'] . ' ' . $s['conflict']['first_name'] . ' ' . $s['conflict']['last_name']) ?>
            <?= schedule_format_time($s['conflict']['planned_start']) ?>&ndash;
            <?= schedule_format_time($s['conflict']['planned_end']) ?>
          </li>
        <?php endforeach; ?>
      </ul>
    </div>
  <?php endif; ?>

  <form method="post" action="" novalidate>
    <?= csrf_field() ?>

    <div class="field">
      <label for="employee_id">Guard</label>
      <select id="employee_id" name="employee_id" required>
        <option value="">Select a guard</option>
        <?php foreach ($guards as $g): ?>
          <option value="<?= (int) $g['employee_id'] ?>" <?= (string) ($values['employee_id'] ?? '') === (string) $g['employee_id'] ? 'selected' : '' ?>>
            <?= h($g['employee_code']) ?> &mdash; <?= h($g['first_name'] . ' ' . $g['last_name']) ?>
          </option>
        <?php endforeach; ?>
      </select>
    </div>

    <div class="field">
      <label for="post_id">Post</label>
      <select id="post_id" name="post_id" required>
        <option value="">Select a post</option>
        <?php foreach ($posts as $p): ?>
          <option value="<?= (int) $p['id'] ?>" <?= (string) ($values['post_id'] ?? '') === (string) $p['id'] ? 'selected' : '' ?>>
            <?= h($p['name']) ?>
          </option>
        <?php endforeach; ?>
      </select>
    </div>

    <div class="field">
      <label for="shift_template_id">Shift template</label>
      <select id="shift_template_id" name="shift_template_id">
        <option value="">Manual times (Reliever)</option>
        <?php foreach ($templates as $t): ?>
          <option value="<?= (int) $t['id'] ?>" <?= (string) ($values['shift_template_id'] ?? '') === (string) $t['id'] ? 'selected' : '' ?>>
            <?= h($t['name']) ?> (<?= h($t['type']) ?>)
            <?php if ($t['start_time'] && $t['end_time']): ?>
              &mdash; <?= schedule_format_time($t['start_time']) ?> to <?= schedule_format_time($t['end_time']) ?>
            <?php endif; ?>
          </option>
        <?php endforeach; ?>
      </select>
    </div>

    <div class="field">
      <label for="start_date">Start date</label>
      <input type="date" id="start_date" name="start_date"
             value="<?= h($values['start_date']) ?>" required>
    </div>

    <div class="field">
      <label for="end_date">End date</label>
      <input type="date" id="end_date" name="end_date"
             value="<?= h($values['end_date']) ?>" required>
    </div>

    <div class="field">
      <label for="planned_start">Planned start</label>
      <input type="time" id="planned_start" name="planned_start"
             value="<?= h($values['planned_start']) ?>" required>
    </div>

    <div class="field">
      <label for="planned_end">Planned end</label>
      <input type="time" id="planned_end" name="planned_end"
             value="<?= h($values['planned_end']) ?>" required>
    </div>

    <div class="field">
      <label for="segment_note">Segment note (optional)</label>
      <input type="text" id="segment_note" name="segment_note"
             value="<?= h($values['segment_note']) ?>" maxlength="255">
    </div>

    <div class="actions">
      <button class="button button-primary" type="submit">Assign segments</button>
      <a class="button button-secondary" href="<?= url('admin/scheduling.php') ?>">Cancel</a>
    </div>
  </form>
</div>
<?php require __DIR__ . '/../includes/layout-footer.php';