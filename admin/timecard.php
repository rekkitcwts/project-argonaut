<?php declare(strict_types=1);

$page_title = 'Timecard';
require __DIR__ . '/../includes/bootstrap.php';
app_start_session();
require_role('Administrator');

require_once __DIR__ . '/../includes/timecard.php';
require_once __DIR__ . '/../includes/scheduling.php';

global $pdo;

$employeeId = filter_input(INPUT_GET, 'employee_id', FILTER_VALIDATE_INT);
$cutoffKey  = trim($_GET['cutoff_key'] ?? '');

$employees = [];
$stmt = $pdo->query(
    'SELECT employee_id, employee_code, first_name, last_name
     FROM employees
     WHERE employment_status = \'active\'
     ORDER BY employee_code'
);
$employees = $stmt->fetchAll();

$selectedEmployee = null;
$selectedCutoff   = null;
$rows             = [];
$summary          = null;

if ($employeeId !== null && $employeeId !== false && $cutoffKey !== '') {
    $stmt = $pdo->prepare(
        'SELECT employee_id, employee_code, first_name, last_name
         FROM employees WHERE employee_id = ?'
    );
    $stmt->execute([$employeeId]);
    $selectedEmployee = $stmt->fetch();

    if (!$selectedEmployee) {
        flash('error', 'Employee not found.');
    } else {
        $selectedCutoff = timecard_parse_cutoff_key($cutoffKey);
        if ($selectedCutoff === null) {
            flash('error', 'Invalid cutoff period.');
            $selectedCutoff = null;
        } else {
            $stmt = $pdo->prepare(
                'SELECT a.id, a.work_date, a.time_in, a.time_out, a.hours_worked,
                        a.edited_at, a.edited_by, a.edit_reason, a.schedule_id,
                        e.employee_code, e.first_name, e.last_name,
                        ed.employee_code AS edited_by_code,
                        sch.id AS schedule_segment_id,
                        sch.work_date AS sched_date,
                        sch.planned_start, sch.planned_end, sch.status AS sched_status,
                        p.name AS post_name, t.name AS template_name
                 FROM attendance a
                 JOIN employees e ON a.employee_id = e.employee_id
                 LEFT JOIN employees ed ON a.edited_by = ed.employee_id
                 LEFT JOIN schedules sch ON a.schedule_id = sch.id
                 LEFT JOIN posts p ON sch.post_id = p.id
                 LEFT JOIN shift_templates t ON sch.shift_template_id = t.id
                 WHERE a.employee_id = ?
                   AND a.work_date BETWEEN ? AND ?
                 ORDER BY a.work_date ASC, a.time_in ASC'
            );
            $stmt->execute([
                $employeeId,
                $selectedCutoff['start_date'],
                $selectedCutoff['end_date'],
            ]);
            $rows = $stmt->fetchAll();

            $totalDays   = 0;
            $totalHours  = 0.0;
            $incomplete  = 0;
            foreach ($rows as $row) {
                $hours = timecard_resolve_hours($row);
                if ($row['time_out'] !== null && $row['time_out'] !== '') {
                    $totalDays++;
                    $totalHours += $hours ?? 0.0;
                } else {
                    $incomplete++;
                }
            }
            $summary = [
                'total_days'   => $totalDays,
                'total_hours'  => $totalHours,
                'incomplete'   => $incomplete,
            ];
        }
    }
}

require __DIR__ . '/../includes/layout-header.php';
?>
<div class="page-header"><h1>Timecard</h1></div>

<?= flash_display() ?>

<div class="form">
  <form method="get" action="" novalidate>
    <?= csrf_field() ?>

    <div class="field">
      <label for="employee_id">Employee</label>
      <select id="employee_id" name="employee_id" required>
        <option value="">Select an employee</option>
        <?php foreach ($employees as $emp): ?>
          <option value="<?= (int) $emp['employee_id'] ?>" <?= $employeeId !== null && (int) $employeeId === (int) $emp['employee_id'] ? 'selected' : '' ?>>
            <?= h($emp['employee_code']) ?> &mdash; <?= h($emp['first_name'] . ' ' . $emp['last_name']) ?>
          </option>
        <?php endforeach; ?>
      </select>
    </div>

    <div class="field">
      <label for="cutoff_key">Cutoff period</label>
      <select id="cutoff_key" name="cutoff_key" required>
        <option value="">Select a period</option>
        <?php foreach (timecard_list_cutoffs() as $c): ?>
          <option value="<?= h($c['cutoff_key']) ?>" <?= $cutoffKey === $c['cutoff_key'] ? 'selected' : '' ?>>
            <?= h($c['label']) ?>
          </option>
        <?php endforeach; ?>
      </select>
    </div>

    <div class="actions">
      <button class="button button-primary" type="submit">View timecard</button>
    </div>
  </form>
</div>

<?php if ($selectedEmployee && $selectedCutoff): ?>
  <div class="page-header" style="margin-top: 2rem;">
    <h2><?= h($selectedEmployee['first_name'] . ' ' . $selectedEmployee['last_name']) ?> &middot; <?= h($selectedEmployee['employee_code']) ?></h2>
    <span class="badge" style="background:#e5e7eb; color:#374151;"><?= h($selectedCutoff['label']) ?></span>
  </div>

  <div class="form">
    <div style="display:flex; gap:1rem; flex-wrap:wrap; align-items:flex-end; margin-bottom:1rem;">
      <div>
        <strong>Days present:</strong> <?= (int) $summary['total_days'] ?>
      </div>
      <div>
        <strong>Total hours:</strong> <?= number_format($summary['total_hours'], 2) ?> h
      </div>
      <?php if ($summary['incomplete'] > 0): ?>
        <div style="color:#991b1b;">
          <strong><?= (int) $summary['incomplete'] ?> incomplete record(s)</strong> (timed in, not timed out &mdash; excluded from totals)
        </div>
      <?php endif; ?>
      <div style="margin-left:auto;">
        <a class="button-link" href="timecard_add.php?employee_id=<?= (int) $employeeId ?>&amp;cutoff_key=<?= h($cutoffKey) ?>">+ Add missing entry</a>
      </div>
    </div>
  </div>

  <div class="table-wrap">
    <table>
      <thead>
        <tr>
          <th>Date</th>
          <th>Time In</th>
          <th>Time Out</th>
          <th>Hours</th>
          <th>Scheduled</th>
          <th>Status</th>
          <th style="width: 160px;">Action</th>
        </tr>
      </thead>
      <tbody>
        <?php if (count($rows) === 0): ?>
          <tr>
            <td colspan="7">No attendance records for <?= h($selectedCutoff['label']) ?>.</td>
          </tr>
        <?php else: ?>
          <?php foreach ($rows as $row): ?>
            <?php
            $hours    = timecard_resolve_hours($row);
            $isOpen   = $row['time_out'] === null || $row['time_out'] === '';
            $isEdited = $row['edited_at'] !== null;
            ?>
            <tr>
              <td><?= h($row['work_date']) ?></td>
              <td><?= h($row['time_in'] ?? '—') ?></td>
              <td><?= $isOpen ? '—' : h($row['time_out']) ?></td>
              <td><?= $isOpen ? '<span style="color:#991b1b;"><strong>—</strong> incomplete</span>' : timecard_format_hours($hours) ?></td>
              <td>
                <?php if ($row['schedule_segment_id']): ?>
                  <?= schedule_format_time($row['planned_start']) ?> &ndash;
                  <?= schedule_format_time($row['planned_end']) ?>
                  <?php if ($row['post_name']): ?>
                    <br><small class="note"><?= h($row['post_name']) ?></small>
                  <?php endif; ?>
                <?php else: ?>
                  —
                <?php endif; ?>
              </td>
              <td>
                <a class="button-link" href="timecard_edit.php?id=<?= (int) $row['id'] ?>&amp;employee_id=<?= (int) $employeeId ?>&amp;cutoff_key=<?= h($cutoffKey) ?>">Edit</a>
              </td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
<?php endif; ?>

<?php require __DIR__ . '/../includes/layout-footer.php';