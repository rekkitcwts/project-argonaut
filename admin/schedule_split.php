<?php declare(strict_types=1);

$page_title = 'Split Shift Segment';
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

if ($seg['planned_start'] === $seg['planned_end']) {
    flash('error', 'Cannot split a segment with zero duration.');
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

$errors = [];
$values = [
    'employee_id'     => (int) $seg['employee_id'],
    'post_id'         => (int) $seg['post_id'],
    'work_date'       => $seg['work_date'],
    'planned_start'   => $seg['planned_start'],
    'planned_end'     => $seg['planned_end'],
    'segment_note'    => $seg['segment_note'] ?? '',
    'second_guard_id' => '',
    'second_post_id'  => '',
    'second_note'     => '',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid()) {
        $errors[] = 'Invalid request. Please resubmit the form.';
    } else {
        $values = [
            'employee_id'     => trim($_POST['employee_id'] ?? ''),
            'post_id'         => trim($_POST['post_id'] ?? ''),
            'work_date'       => trim($_POST['work_date'] ?? ''),
            'planned_start'   => trim($_POST['planned_start'] ?? ''),
            'planned_end'     => trim($_POST['planned_end'] ?? ''),
            'segment_note'    => trim($_POST['segment_note'] ?? ''),
            'second_guard_id' => trim($_POST['second_guard_id'] ?? ''),
            'second_post_id'  => trim($_POST['second_post_id'] ?? ''),
            'second_note'     => trim($_POST['second_note'] ?? ''),
        ];

        $midpoint = schedule_compute_hours($values['planned_start'], $values['planned_end']) / 2;
        $midTime = (new DateTime($values['work_date'] . ' ' . $values['planned_start']))
            ->modify("+$midpoint hours")
            ->format('H:i:s');

        if (empty($errors)) {
            $conflict1 = schedule_find_overlap(
                $pdo,
                (int) $values['employee_id'],
                $values['work_date'],
                $values['planned_start'],
                $midTime,
                (int) $id
            );
            if ($conflict1) {
                $errors[] = 'First half overlaps existing segment.';
            }

            // Determine second-half guard for overlap check
            $secondEmpIdForCheck = ($values['second_guard_id'] !== '')
                ? (int) $values['second_guard_id']
                : (int) $values['employee_id'];

            if ($secondEmpIdForCheck === (int) $values['employee_id']) {
                // Same guard: exclude the original segment (being shrunk to midTime)
                $excludeId = (int) $id;
            } else {
                $excludeId = null;
            }
            $conflict2 = schedule_find_overlap(
                $pdo,
                $secondEmpIdForCheck,
                $values['work_date'],
                $midTime,
                $values['planned_end'],
                $excludeId
            );
            if ($conflict2) {
                $guardLabel = ($secondEmpIdForCheck === (int) $values['employee_id'])
                    ? 'same guard'
                    : 'guard ' . h($conflict2['employee_code']);
                $errors[] = 'Second half overlaps existing segment for ' . $guardLabel;
            }
        }

        if (empty($errors)) {
            try {
                $pdo->beginTransaction();
                $firstHours = schedule_compute_hours($values['planned_start'], $midTime);
                $stmt = $pdo->prepare(
                    'UPDATE schedules
                         SET planned_end = ?, planned_hours = ?, segment_note = ?,
                             updated_at = CURRENT_TIMESTAMP
                     WHERE id = ?'
                );
                $stmt->execute([
                    $midTime,
                    $firstHours,
                    $values['segment_note'] === '' ? null : $values['segment_note'],
                    (int) $id,
                ]);

                if ($values['second_guard_id'] !== '') {
                    $secondHours = schedule_compute_hours($midTime, $values['planned_end']);
                    $secondEmployeeId = (int) $values['second_guard_id'];
                    $secondPostId = (int) ($values['second_post_id'] ?? $seg['post_id']);
                } else {
                    $secondHours = schedule_compute_hours($midTime, $values['planned_end']);
                    $secondEmployeeId = (int) $values['employee_id'];
                    $secondPostId = (int) ($values['post_id'] ?? $seg['post_id']);
                }

                $insert = $pdo->prepare(
                    'INSERT INTO schedules
                         (employee_id, post_id, shift_template_id, work_date,
                          planned_start, planned_end, planned_hours, segment_note,
                          status, created_by, created_at, updated_at)
                     VALUES (?, ?, NULL, ?, ?, ?, ?, ?, \'SCHEDULED\', ?, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)'
                );
                $insert->execute([
                    $secondEmployeeId,
                    $secondPostId,
                    $values['work_date'],
                    $midTime,
                    $values['planned_end'],
                    $secondHours,
                    $values['second_note'] === '' ? null : $values['second_note'],
                    (int) $_SESSION['user_id'],
                ]);

                $pdo->commit();
                flash('success', 'Segment split into two halves.');
                redirect(url('admin/scheduling.php'));
            } catch (PDOException $e) {
                $pdo->rollBack();
                $errors[] = 'Could not split the segment. Please try again.';
            }
        }
    }
}

require __DIR__ . '/../includes/layout-header.php';
?>
<div class="page-header"><h1>Split Shift Segment</h1></div>

<?= flash_display() ?>

<div class="form">
  <?php foreach ($errors as $error): ?>
    <div class="flash error"><?= h($error) ?></div>
  <?php endforeach; ?>

  <form method="post" action="" novalidate>
    <?= csrf_field() ?>
    <input type="hidden" name="id" value="<?= (int) $id ?>">

    <div class="field">
      <label for="employee_id">Guard (first half)</label>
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
    </div>

    <div class="field">
      <label for="segment_note">Segment note (optional)</label>
      <input type="text" id="segment_note" name="segment_note"
             value="<?= h($values['segment_note']) ?>" maxlength="255">
      <small class="note">e.g. "first half of split shift"</small>
    </div>

    <hr>

    <div class="field">
      <label for="second_guard_id">Guard (second half, optional)</label>
      <select id="second_guard_id" name="second_guard_id">
        <option value="">Same guard</option>
        <?php foreach ($guards as $g): ?>
          <option value="<?= (int) $g['employee_id'] ?>" <?= (string) ($values['second_guard_id'] ?? '') === (string) $g['employee_id'] ? 'selected' : '' ?>>
            <?= h($g['employee_code']) ?> &mdash; <?= h($g['first_name'] . ' ' . $g['last_name']) ?>
          </option>
        <?php endforeach; ?>
      </select>
    </div>

    <div class="field">
      <label for="second_post_id">Post (second half)</label>
      <select id="second_post_id" name="second_post_id">
        <option value="">Same as above</option>
        <?php foreach ($posts as $p): ?>
          <option value="<?= (int) $p['id'] ?>" <?= (string) ($values['second_post_id'] ?? '') === (string) $p['id'] ? 'selected' : '' ?>>
            <?= h($p['name']) ?>
          </option>
        <?php endforeach; ?>
      </select>
    </div>

    <div class="field">
      <label for="second_note">Segment note (second half, optional)</label>
      <input type="text" id="second_note" name="second_note"
             value="<?= h($values['second_note']) ?>" maxlength="255">
      <small class="note">e.g. "second half of split shift"</small>
    </div>

    <div class="actions">
      <button class="button button-primary" type="submit">Split segment</button>
      <a class="button button-secondary" href="<?= url('admin/scheduling.php') ?>">Cancel</a>
    </div>
  </form>
</div>
<?php require __DIR__ . '/../includes/layout-footer.php';