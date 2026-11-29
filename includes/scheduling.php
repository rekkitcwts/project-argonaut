<?php
declare(strict_types=1);

/*
 * Scheduling helpers (Phase 3).
 * Reusable segment datetime range, overlap detection, and role checks.
 */

if (!defined('APP_DB_HOST')) {
    http_response_code(500);
    exit('Application configuration is missing.');
}

/*
 * Return true when the logged-in user is an Area Operations Officer.
 */
function is_aoo(): bool
{
    $user = current_user();
    return $user !== null && $user['role_name'] === 'AOO';
}

/*
 * Return true when the user can manage schedules (Administrator or AOO).
 */
function can_manage_schedules(): bool
{
    return is_admin() || is_aoo();
}

/*
 * Require scheduling management rights; 403 otherwise.
 */
function require_schedule_management(): void
{
    require_auth();
    if (!can_manage_schedules()) {
        http_response_code(403);
        require __DIR__ . '/layout-header.php';
        ?>
<div class="form">
  <div class="page-header"><h1>Forbidden</h1></div>
  <div class="flash error">You do not have permission to manage schedules.</div>
  <div class="actions">
    <a class="button button-primary" href="<?= url('index.php') ?>">Back to dashboard</a>
  </div>
</div>
<?php
        require __DIR__ . '/layout-footer.php';
        exit;
    }
}

/*
 * Compute the actual datetime range for a schedule segment.
 *
 * If planned_end <= planned_start (overnight segment, e.g. 22:00-06:00),
 * the end is rolled forward one calendar day.
 *
 * Returns: ['start' => DateTime, 'end' => DateTime]
 */
function schedule_segment_range(string $work_date, string $planned_start, string $planned_end): array
{
    $start = new DateTime($work_date . ' ' . $planned_start);
    $end = new DateTime($work_date . ' ' . $planned_end);
    if ($end <= $start) {
        $end->modify('+1 day');
    }
    return ['start' => $start, 'end' => $end];
}

/*
 * Return true when two datetime ranges overlap.
 * Touching ranges (end == start) do NOT overlap.
 */
function segments_overlap(array $range1, array $range2): bool
{
    return $range1['start'] < $range2['end'] && $range1['end'] > $range2['start'];
}

/*
 * Format a TIME value for display (e.g. "06:00 AM").
 */
function schedule_format_time(?string $time): string
{
    if ($time === null || $time === '') {
        return '—';
    }
    $dt = new DateTime('1970-01-01 ' . $time);
    return $dt->format('g:i A');
}

/*
 * Find a non-cancelled schedule segment for an employee that overlaps with
 * the proposed segment. Returns the conflicting segment row, or null.
 *
 * Compares actual datetime ranges (handles overnight), not just work_date.
 * $exclude_id lets you skip the segment being edited.
 */
function schedule_find_overlap(
    PDO $pdo,
    int $employee_id,
    string $work_date,
    string $planned_start,
    string $planned_end,
    ?int $exclude_id = null
): ?array {
    $newRange = schedule_segment_range($work_date, $planned_start, $planned_end);

    // Only segments on the same day, day before, or day after can overlap.
    $dayBefore = (new DateTime($work_date))->modify('-1 day')->format('Y-m-d');
    $dayAfter = (new DateTime($work_date))->modify('+1 day')->format('Y-m-d');

    $stmt = $pdo->prepare(
        'SELECT s.*, e.employee_code, e.first_name, e.last_name
         FROM schedules s
         JOIN employees e ON s.employee_id = e.employee_id
         WHERE s.employee_id = ?
           AND s.status != \'CANCELLED\'
           AND s.work_date BETWEEN ? AND ?'
    );
    $stmt->execute([$employee_id, $dayBefore, $dayAfter]);

    while ($row = $stmt->fetch()) {
        if ($exclude_id !== null && (int) $row['id'] === (int) $exclude_id) {
            continue;
        }
        $existingRange = schedule_segment_range(
            $row['work_date'],
            $row['planned_start'],
            $row['planned_end']
        );
        if (segments_overlap($newRange, $existingRange)) {
            return $row;
        }
    }
    return null;
}

/*
 * Find schedule segments for an employee that cover a given moment.
 * Used to link a time-in to its scheduled segment.
 * Returns rows where the moment falls within [planned_start, planned_end].
 */
function schedule_segments_covering_moment(
    PDO $pdo,
    int $employee_id,
    DateTime $moment
): array {
    $dateStr = $moment->format('Y-m-d');
    $dayBefore = (clone $moment)->modify('-1 day')->format('Y-m-d');

    $stmt = $pdo->prepare(
        'SELECT s.*
         FROM schedules s
         WHERE s.employee_id = ?
           AND s.status != \'CANCELLED\'
           AND s.work_date BETWEEN ? AND ?'
    );
    $stmt->execute([$employee_id, $dayBefore, $dateStr]);

    $matches = [];
    while ($row = $stmt->fetch()) {
        $range = schedule_segment_range(
            $row['work_date'],
            $row['planned_start'],
            $row['planned_end']
        );
        if ($moment >= $range['start'] && $moment <= $range['end']) {
            $matches[] = $row;
        }
    }
    return $matches;
}

/*
 * Compute planned hours from start/end times, handling overnight.
 * Returns hours as float (e.g. 8.0, 4.5).
 */
function schedule_compute_hours(string $planned_start, string $planned_end): float
{
    $range = schedule_segment_range('1970-01-01', $planned_start, $planned_end);
    $seconds = (int) ($range['end']->getTimestamp() - $range['start']->getTimestamp());
    return max(0.0, round($seconds / 3600, 2));
}

/*
 * Return availability warning messages (non-blocking) for a proposed segment.
 * Warns if the guard already has a segment that day, or if the segment starts
 * within 8 hours of the previous segment ending.
 */
function schedule_availability_warnings(
    PDO $pdo,
    int $employee_id,
    string $work_date,
    string $planned_start,
    string $planned_end,
    ?int $exclude_id = null
): array {
    $warnings = [];

    $newStart = new DateTime($work_date . ' ' . $planned_start);

    // Fetch non-cancelled segments for this guard around this date.
    $dayBefore = (new DateTime($work_date))->modify('-1 day')->format('Y-m-d');
    $dayAfter = (new DateTime($work_date))->modify('+1 day')->format('Y-m-d');

    $stmt = $pdo->prepare(
        'SELECT s.id, s.work_date, s.planned_start, s.planned_end
         FROM schedules s
         WHERE s.employee_id = ?
           AND s.status != \'CANCELLED\'
           AND s.work_date BETWEEN ? AND ?'
    );
    $stmt->execute([$employee_id, $dayBefore, $dayAfter]);

    $hasSameDaySegment = false;
    $previousEnd = null;

    while ($row = $stmt->fetch()) {
        if ($exclude_id !== null && (int) $row['id'] === (int) $exclude_id) {
            continue;
        }
        $range = schedule_segment_range(
            $row['work_date'],
            $row['planned_start'],
            $row['planned_end']
        );

        // Same-day segment warning (any segment on the same work_date).
        if ($row['work_date'] === $work_date) {
            $hasSameDaySegment = true;
        }

        // Track the most recent segment ending before the new start.
        if ($range['end'] < $newStart) {
            if ($previousEnd === null || $range['end'] > $previousEnd) {
                $previousEnd = $range['end'];
            }
        }
    }

    if ($hasSameDaySegment) {
        $warnings[] = 'This guard already has a segment scheduled on ' . $work_date . '.';
    }

    if ($previousEnd !== null) {
        $hoursUntilStart = (int) ($newStart->getTimestamp() - $previousEnd->getTimestamp()) / 3600;
        if ($hoursUntilStart > 0 && $hoursUntilStart < 8) {
            $warnings[] = 'Segment starts ' . round($hoursUntilStart, 1) . ' hours after the previous segment ended (less than 8 hours rest).';
        }
    }

    return $warnings;
}