<?php declare(strict_types=1);

$page_title = 'Edit Schedule Segment';
require __DIR__ . '/../includes/bootstrap.php';
app_start_session();
require_schedule_management();

require_once __DIR__ . '/../includes/scheduling.php';

global $pdo;

$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if ($id === null || $id === false) {
    flash('error', 'Invalid segment ID.');
    redirect(url('admin/scheduling.php'));
}

$stmt = $pdo->prepare(
    'SELECT s.*, e.employee_code, e.first_name, e.last_name
     FROM schedules s
     JOIN employees e ON s.employee_id = e.employee_id
     WHERE s.id = ?'
);
$stmt->execute([(int) $id]);
$seg = $stmt->fetch();

if (!$seg) {
    flash('error', 'Schedule segment not found.');
    redirect(url('admin/scheduling.php'));
}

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
    'employee_id'     => $seg['employee_id'],
    'post_id'         => $seg['post_id'],
    'shift_template_id' => $seg['shift_template_id'],
    'work_date'       => $seg['work_date'],
    'planned_start'   => $seg['planned_start'],
    'planned_end'     => $seg['planned_end'],
    'segment_note'    => $seg['segment_note'] ?? '',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid()) {
        $errors[] = 'Invalid request. Please resubmit the form.';
    } else {
        $values = [
            'employee_id'     => trim($_POST['employee_id'] ?? ''),
            'post_id'         => trim($_POST['post_id'] ?? ''),
            'shift_template_id' => trim($_POST['shift_template_id'] ?? ''),
            'work_date'       => trim($_POST['work_date'] ?? ''),
            'planned_start'   => trim($_POST['planned_start'] ?? ''),
            'planned_end'     => trim($_POST['planned_end'] ?? ''),
            'segment_note'    => trim($_POST['segment_note'] ?? ''),
        ];

        if ($values['employee_id'] === '') { $errors[] = 'Please select a guard.'; }
        if ($values['post_id'] === '') { $errors[] = 'Please select a post.'; }
        if ($values['work_date'] === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $values['work_date'])) {
            $errors[] = 'Please enter a valid date.';
        }
        if ($values['planned_start'] === '' || !preg_match('/^\d{2}:\d{2}$/', $values['planned_start'])) {
            $errors[] = 'Please enter a valid start time.';
        }
        if ($values['planned_end'] === '' || !preg_match('/^\d{2}:\d{2}$/', $values['planned_end'])) {
            $errors[] = 'Please enter a valid end time.';
        }

        if (empty($errors)) {
            $plannedHours = schedule_compute_hours($values['planned_start'], $values['planned_end']);

            $conflict = schedule_find_overlap(
                $pdo,
                (int) $values['employee_id'],
                $values['work_date'],
                $values['planned_start'],
                $values['planned_end'],
                (int) $id
            );
            if ($conflict) {
                $errors[] = 'Overlaps existing segment for '
                    . h($conflict['employee_code'] . ' ' . $conflict['first_name'] . ' ' . $conflict['last_name'])
                    . ' on ' . h($conflict['work_date'])
                    . ' ' . schedule_format_time($conflict['planned_start'])
                    . '&ndash;' . schedule_format_time($conflict['planned_end']);
            }
        }

        if (empty($errors)) {
            try {
                $stmt = $pdo->prepare(
                    'UPDATE schedules
                         SET employee_id = ?, post_id = ?, shift_template_id = ?,
                             work_date = ?, planned_start = ?, planned_end = ?,
                             planned_hours = ?, segment_note = ?,
                             updated_at = CURRENT_TIMESTAMP
                     WHERE id = ?'
                );
                $stmt->execute([
                    (int) $values['employee_id'],
                    (int) $values['post_id'],
                    $values['shift_template_id'] === '' ? null : (int) $values['shift_template_id'],
                    $values['work_date'],
                    $values['planned_start'],
                    $values['planned_end'],
                    $plannedHours,
                    $values['segment_note'] === '' ? null : $values['segment_note'],
                    (int) $id,
                ]);
                flash('success', 'Schedule segment updated.');
                redirect(url('admin/scheduling.php'));
            } catch (PDOException $e) {
                $errors[] = 'Could not update the segment. Please try again.';
            }
        }
    }
}

require __DIR__ . '/../includes/layout-header.php';
?>
<div class="page-header"><h1>Edit Schedule Segment</h1></div>

<?= flash_display() ?>

<div class="form">
  <?php foreach ($errors as $error): ?>
    <div class="flash error"><?= h($error) ?></div>
  <?php endforeach; ?>

  <form method="post" action="" novalidate>
    <?= csrf_field() ?>
    <input type="hidden" name="id" value="<?= (int) $id ?>">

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
      <small class="note">Pre-fills start/end times. You can still adjust them below.</small>
    </div>

    <div class="field">
      <label for="work_date">Work date</label>
      <input type="date" id="work_date" name="work_date"
             value="<?= h($values['work_date']) ?>" required>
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
      <small class="note">If end is earlier than start, it is treated as an overnight shift ending the next day.</small>
    </div>

    <div class="field">
      <label for="segment_note">Segment note (optional)</label>
      <input type="text" id="segment_note" name="segment_note"
             value="<?= h($values['segment_note']) ?>" maxlength="255">
      <small class="note">e.g. "first half of split shift"</small>
    </div>

    <div class="actions">
      <button class="button button-primary" type="submit">Save changes</button>
      <a class="button button-secondary" href="<?= url('admin/scheduling.php') ?>">Cancel</a>
    </div>
  </form>
</div>
<?php require __DIR__ . '/../includes/layout-footer.php';