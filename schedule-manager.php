<?php
require __DIR__ . '/config.php';
requireAdmin();

$page = 'schedules';

/** Ensure columns used by collection monitoring exist on older installations. */
function ensureScheduleMonitoringColumns(): void
{
    try {
        $columns = query('SHOW COLUMNS FROM schedules');
        $names = array_column($columns, 'Field');
        if (!in_array('coverage_area', $names, true)) {
            query("ALTER TABLE schedules ADD COLUMN coverage_area VARCHAR(100) NOT NULL DEFAULT 'Barangay-wide'");
        }
        if (!in_array('operational_status', $names, true)) {
            query("ALTER TABLE schedules ADD COLUMN operational_status ENUM('Scheduled','Completed','Postponed','Missed') NOT NULL DEFAULT 'Scheduled'");
        }
        if (!in_array('postponed_reason', $names, true)) {
            query("ALTER TABLE schedules ADD COLUMN postponed_reason VARCHAR(255) NOT NULL DEFAULT ''");
        }
        if (!in_array('rescheduled_date', $names, true)) {
            query('ALTER TABLE schedules ADD COLUMN rescheduled_date DATE NULL');
        }
    } catch (Throwable $e) {
        // The migration file is the preferred installation path; don't expose DB errors in the UI.
    }
}
ensureScheduleMonitoringColumns();

function scheduleRedirect(string $view, string $date, string $search = ''): void
{
    $params = ['view' => $view, 'date' => $date];
    if ($search !== '') $params['q'] = $search;
    header('Location: schedule-manager.php?' . http_build_query($params));
    exit;
}

function validIsoDate(string $date): bool
{
    $parsed = DateTime::createFromFormat('!Y-m-d', $date);
    return $parsed instanceof DateTime && $parsed->format('Y-m-d') === $date;
}

function sendScheduleNotice(array $schedule, string $message): array
{
    $gateway = new MockSmsGateway(SMS_FAIL_RATE);
    if (SMS_PROVIDER === 'http') {
        $gateway = new HttpSmsGateway(SMS_HTTP_URL, SMS_HTTP_API_KEY, SMS_HTTP_SENDER);
    }
    $sms = new SmsNotification($gateway);
    return $sms->sendBatch($sms->compileRecipients(), $message, (int)$schedule['schedule_id'], null);
}

$search = trim((string)($_GET['q'] ?? ''));
$view = in_array($_GET['view'] ?? '', ['month', 'week', 'list'], true) ? (string)$_GET['view'] : 'month';
$selectedDate = trim((string)($_GET['date'] ?? date('Y-m-d')));
if (!validIsoDate($selectedDate)) $selectedDate = date('Y-m-d');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $action = (string)($_POST['action'] ?? '');
    $scheduleId = (int)($_POST['schedule_id'] ?? 0);

    if ($action === 'save_schedule') {
        $date = trim((string)($_POST['collection_date'] ?? ''));
        $start = trim((string)($_POST['start_time'] ?? ''));
        $end = trim((string)($_POST['end_time'] ?? ''));
        $area = trim((string)($_POST['coverage_area'] ?? 'Barangay-wide'));
        $notes = trim((string)($_POST['notes'] ?? ''));
        $wasteTypes = implode(',', parseWasteTypes($_POST['waste_type'] ?? []));
        $existing = $scheduleId > 0 ? fetchOne('SELECT * FROM schedules WHERE schedule_id=?', [$scheduleId]) : null;

        if ($scheduleId > 0 && (!$existing || $existing['status'] !== 'Draft')) {
            flash('Published schedules cannot be edited. Record the collection outcome instead.');
        } elseif (!validIsoDate($date) || $start === '' || $end === '' || $area === '' || $notes === '' || $wasteTypes === '') {
            flash('Complete all required schedule fields and choose at least one waste type.');
        } elseif ($date < date('Y-m-d')) {
            flash('Past dates are not allowed. Please choose today or a future date.');
        } elseif ($start >= $end) {
            flash('End time must be later than the start time.');
        } elseif (strlen($area) > 100 || strlen($notes) > 255) {
            flash('Coverage area must be at most 100 characters and notes at most 255 characters.');
        } else {
            if ($existing) {
                query('UPDATE schedules SET collection_date=?,start_time=?,end_time=?,coverage_area=?,notes=?,waste_types=? WHERE schedule_id=?', [$date,$start,$end,$area,$notes,$wasteTypes,$scheduleId]);
                logScheduleAction($scheduleId, 'updated', 'Draft schedule updated.');
                flash('Draft schedule updated.');
            } else {
                $scheduleId = (int)query("INSERT INTO schedules (collection_date,start_time,end_time,coverage_area,notes,waste_types,status,operational_status,created_by) VALUES (?,?,?,?,?,?, 'Draft','Scheduled',?)", [$date,$start,$end,$area,$notes,$wasteTypes,(int)currentAdmin()['admin_id']], true);
                logScheduleAction($scheduleId, 'created', 'Draft schedule created.');
                flash('Draft schedule created.');
            }
        }
        scheduleRedirect($view, $selectedDate, $search);
    }

    if ($action === 'publish_schedule') {
        $schedule = $scheduleId > 0 ? fetchOne('SELECT * FROM schedules WHERE schedule_id=?', [$scheduleId]) : null;
        if (!$schedule || $schedule['status'] !== 'Draft') {
            flash('Only draft schedules can be published.');
        } elseif ((string)$schedule['collection_date'] < date('Y-m-d')) {
            flash('A schedule with a past collection date cannot be published.');
        } else {
            query("UPDATE schedules SET status='Active' WHERE schedule_id=? AND status='Draft'", [$scheduleId]);
            $schedule['status'] = 'Active';
            logScheduleAction($scheduleId, 'published', 'Schedule published; resident notification submissions started.');
            try {
                $result = sendScheduleNotice($schedule, 'Barangay Talusan: Waste collection on ' . date('F j', strtotime($schedule['collection_date'])) . ' from ' . fmtTime($schedule['start_time']) . ' to ' . fmtTime($schedule['end_time']) . ' in ' . ($schedule['coverage_area'] ?? 'Barangay-wide') . '. Waste: ' . wasteTypeLabels($schedule['waste_types']) . '.');
                logScheduleAction($scheduleId, 'notification', 'Publication SMS processed: ' . (int)$result['sent'] . ' sent, ' . (int)$result['failed'] . ' failed.');
                flash('Schedule published. SMS processed: ' . (int)$result['sent'] . ' sent, ' . (int)$result['failed'] . ' failed.');
            } catch (Throwable $e) {
                logScheduleAction($scheduleId, 'notification_failed', 'Schedule was published, but SMS processing failed.');
                flash('Schedule published, but SMS could not be processed.');
            }
        }
        scheduleRedirect($view, $selectedDate, $search);
    }

    if ($action === 'record_outcome') {
        $outcome = (string)($_POST['operational_status'] ?? '');
        $reason = trim((string)($_POST['postponed_reason'] ?? ''));
        $rescheduledDate = trim((string)($_POST['rescheduled_date'] ?? ''));
        $schedule = $scheduleId > 0 ? fetchOne('SELECT * FROM schedules WHERE schedule_id=?', [$scheduleId]) : null;
        if (!$schedule || $schedule['status'] !== 'Active') {
            flash('Outcomes can only be recorded for published schedules.');
        } elseif (!in_array($outcome, ['Completed', 'Postponed', 'Missed'], true)) {
            flash('Choose a valid collection outcome.');
        } elseif ($outcome === 'Postponed' && ($reason === '' || strlen($reason) > 255 || !validIsoDate($rescheduledDate) || $rescheduledDate <= date('Y-m-d'))) {
            flash('For a postponement, provide a reason (up to 255 characters) and a future rescheduled date.');
        } else {
            $newRescheduledDate = $outcome === 'Postponed' ? $rescheduledDate : null;
            $newReason = $outcome === 'Postponed' ? $reason : '';
            query('UPDATE schedules SET operational_status=?,postponed_reason=?,rescheduled_date=? WHERE schedule_id=?', [$outcome,$newReason,$newRescheduledDate,$scheduleId]);
            $detail = $outcome === 'Postponed' ? 'Collection postponed: ' . $reason . ' New date: ' . $rescheduledDate . '.' : 'Collection outcome recorded: ' . $outcome . '.';
            logScheduleAction($scheduleId, strtolower($outcome), $detail);
            if (in_array($outcome, ['Postponed', 'Missed'], true)) {
                try {
                    $message = $outcome === 'Postponed'
                        ? 'Barangay Talusan: Waste collection scheduled for ' . date('F j', strtotime($schedule['collection_date'])) . ' in ' . ($schedule['coverage_area'] ?? 'Barangay-wide') . ' has been postponed. Reason: ' . $reason . '. Rescheduled date: ' . date('F j, Y', strtotime($rescheduledDate)) . '.'
                        : 'Barangay Talusan: The waste collection scheduled for ' . date('F j', strtotime($schedule['collection_date'])) . ' in ' . ($schedule['coverage_area'] ?? 'Barangay-wide') . ' was missed. Please await a new announcement.';
                    $result = sendScheduleNotice($schedule, $message);
                    logScheduleAction($scheduleId, 'notification', $outcome . ' SMS processed: ' . (int)$result['sent'] . ' sent, ' . (int)$result['failed'] . ' failed.');
                    flash($outcome . ' outcome recorded. SMS processed: ' . (int)$result['sent'] . ' sent, ' . (int)$result['failed'] . ' failed.');
                } catch (Throwable $e) {
                    logScheduleAction($scheduleId, 'notification_failed', $outcome . ' notice could not be processed.');
                    flash($outcome . ' outcome recorded, but SMS could not be processed.');
                }
            } else {
                flash('Collection marked completed.');
            }
        }
        scheduleRedirect($view, $selectedDate, $search);
    }

    if ($action === 'delete_schedule') {
        if ($scheduleId > 0) {
            try {
                query('DELETE FROM sms_logs WHERE schedule_id=?', [$scheduleId]);
                query('DELETE FROM schedule_logs WHERE schedule_id=?', [$scheduleId]);
                query('DELETE FROM schedules WHERE schedule_id=?', [$scheduleId]);
                flash('Schedule deleted.');
            } catch (Throwable $e) {
                flash('Unable to delete schedule.');
            }
        }
        scheduleRedirect($view, $selectedDate, $search);
    }
}

$monthStart = date('Y-m-01', strtotime($selectedDate));
$monthEnd = date('Y-m-t', strtotime($selectedDate));
$weekStart = date('Y-m-d', strtotime('monday this week', strtotime($selectedDate)));
$weekEnd = date('Y-m-d', strtotime('+6 days', strtotime($weekStart)));
if ($search !== '') {
    $needle = '%' . $search . '%';
    $rows = query('SELECT * FROM schedules WHERE collection_date LIKE ? OR notes LIKE ? OR waste_types LIKE ? OR coverage_area LIKE ? ORDER BY collection_date DESC,start_time ASC', [$needle,$needle,$needle,$needle]);
} elseif ($view === 'week') {
    $rows = query('SELECT * FROM schedules WHERE collection_date BETWEEN ? AND ? ORDER BY collection_date ASC,start_time ASC', [$weekStart,$weekEnd]);
} elseif ($view === 'list') {
    $rows = query('SELECT * FROM schedules ORDER BY collection_date DESC,start_time ASC');
} else {
    $rows = query('SELECT * FROM schedules WHERE collection_date BETWEEN ? AND ? ORDER BY collection_date ASC,start_time ASC', [$monthStart,$monthEnd]);
}
$editId = (int)($_GET['schedule_id'] ?? 0);
$editing = $editId ? fetchOne('SELECT * FROM schedules WHERE schedule_id=?', [$editId]) : null;
$editable = $editing && $editing['status'] === 'Draft';

function renderScheduleRow(array $row): void
{
    $published = $row['status'] !== 'Draft';
    $operational = (string)($row['operational_status'] ?? 'Scheduled');
    $badgeStatus = $published ? 'Published' : 'Draft';
    $payload = h(json_encode($row, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP) ?: '{}');
    echo '<article class="schedule-list-row">';
    echo '<div class="schedule-row-main"><strong>' . h(date('M j, Y', strtotime($row['collection_date']))) . '</strong><small>' . h(fmtTime($row['start_time'])) . ' – ' . h(fmtTime($row['end_time'])) . ' · ' . h($row['coverage_area'] ?? 'Barangay-wide') . '</small>';
    if (!empty($row['postponed_reason'])) echo '<small>Reason: ' . h($row['postponed_reason']) . (!empty($row['rescheduled_date']) ? ' · New date: ' . h(date('M j, Y', strtotime($row['rescheduled_date']))) : '') . '</small>';
    echo '</div>' . wasteChips($row['waste_types']);
    echo '<span class="status-badge ' . ($published ? 'status-active' : 'status-draft') . '">' . h($badgeStatus) . '</span>';
    if ($published && $operational !== 'Scheduled') echo '<span class="status-badge">' . h($operational) . '</span>';
    if (!$published) {
        echo '<button type="button" class="secondary-btn small" data-edit-schedule="' . $payload . '">Edit draft</button>';
        echo '<form method="post" class="inline-form" onsubmit="return confirm(\'Publish this schedule and notify residents by SMS?\')"><input type="hidden" name="csrf_token" value="' . h(csrfToken()) . '"><input type="hidden" name="action" value="publish_schedule"><input type="hidden" name="schedule_id" value="' . (int)$row['schedule_id'] . '"><button class="primary-btn small" type="submit">Publish</button></form>';
    } elseif ($operational === 'Scheduled') {
        echo '<button type="button" class="secondary-btn small" data-outcome-schedule="' . $payload . '">Record outcome</button>';
    }
    echo '</article>';
}

generatePageHeader('Manage Schedule', true);
echo '<link rel="stylesheet" href="schedule-manager.css">';
?>
<section class="schedule-page-head">
  <div><p class="eyebrow">Schedule management</p><h1>Waste collection schedule</h1><p class="muted">Create drafts, publish schedules, and record collection outcomes.</p></div>
  <button type="button" class="primary-btn" data-open-modal="schedule-modal" data-new-schedule>＋ Add Schedule</button>
</section>
<div class="schedule-toolbar">
  <div class="schedule-view-tabs">
    <a class="<?= $view==='month'?'active':'' ?>" href="schedule-manager.php?view=month&amp;date=<?= h($selectedDate) ?>">Month</a>
    <a class="<?= $view==='week'?'active':'' ?>" href="schedule-manager.php?view=week&amp;date=<?= h($selectedDate) ?>">Week</a>
    <a class="<?= $view==='list'?'active':'' ?>" href="schedule-manager.php?view=list&amp;date=<?= h($selectedDate) ?>">List</a>
  </div>
  <form method="get" class="schedule-search"><input type="hidden" name="view" value="<?= h($view) ?>"><input type="hidden" name="date" value="<?= h($selectedDate) ?>"><input type="search" name="q" value="<?= h($search) ?>" placeholder="Search schedules"></form>
</div>
<?php if ($search !== '' || $view === 'list'): ?>
  <div class="panel schedule-list-panel"><h2><?= $search !== '' ? 'Search results' : 'All schedules' ?></h2>
    <?php if ($rows): foreach ($rows as $row) renderScheduleRow($row); else: ?><p class="muted"><?= $search !== '' ? 'No schedules match your search.' : 'No schedules found.' ?></p><?php endif; ?>
  </div>
<?php else: ?>
  <div class="schedule-calendar-head"><strong><?= h($view==='week' ? 'Week of '.$weekStart : date('F Y', strtotime($monthStart))) ?></strong><div>
    <a class="secondary-btn small" href="schedule-manager.php?view=<?= h($view) ?>&amp;date=<?= h(date('Y-m-d', strtotime($view==='week'?'-7 days':'-1 month', strtotime($selectedDate)))) ?>">← Previous</a>
    <a class="secondary-btn small" href="schedule-manager.php?view=<?= h($view) ?>&amp;date=<?= h(date('Y-m-d')) ?>">Today</a>
    <a class="secondary-btn small" href="schedule-manager.php?view=<?= h($view) ?>&amp;date=<?= h(date('Y-m-d', strtotime($view==='week'?'+7 days':'+1 month', strtotime($selectedDate)))) ?>">Next →</a>
  </div></div>
  <?php if ($view === 'week'): ?><div class="schedule-week-grid">
    <?php for ($i=0; $i<7; $i++): $day=date('Y-m-d', strtotime("+$i days", strtotime($weekStart))); ?><section class="schedule-day"><h3><?= h(date('D, M j', strtotime($day))) ?></h3>
      <?php foreach ($rows as $row): if ($row['collection_date'] === $day) renderScheduleRow($row); endforeach; ?>
    </section><?php endfor; ?>
  </div><?php else: $firstDow=(int)date('w', strtotime($monthStart)); $daysInMonth=(int)date('t', strtotime($monthStart)); ?>
    <div class="schedule-month-grid"><?php foreach (['Sun','Mon','Tue','Wed','Thu','Fri','Sat'] as $label): ?><div class="schedule-weekday"><?= h($label) ?></div><?php endforeach; ?>
      <?php for ($i=0; $i<$firstDow; $i++): ?><div class="schedule-day outside"></div><?php endfor; ?>
      <?php for ($dayNum=1; $dayNum<=$daysInMonth; $dayNum++): $day=sprintf('%04d-%02d-%02d', (int)date('Y',strtotime($monthStart)), (int)date('m',strtotime($monthStart)), $dayNum); ?>
        <section class="schedule-day<?= $day===date('Y-m-d')?' today':'' ?>"><h3><?= h((string)$dayNum) ?></h3><?php foreach ($rows as $row): if ($row['collection_date'] === $day) renderScheduleRow($row); endforeach; ?></section>
      <?php endfor; ?>
    </div>
  <?php endif; ?>
<?php endif; ?>

<div id="schedule-modal" class="modal hidden"><div class="modal-card schedule-modal-card">
  <button type="button" class="resident-modal-close" data-close-modal="schedule-modal" aria-label="Close">×</button><h2 id="schedule-modal-title"><?= $editable ? 'Edit Draft Schedule' : 'Add Schedule' ?></h2>
  <form method="post" id="schedule-form"><input type="hidden" name="csrf_token" value="<?= h(csrfToken()) ?>"><input type="hidden" name="action" value="save_schedule"><input type="hidden" name="schedule_id" id="schedule_id" value="<?= h((string)($editable ? $editing['schedule_id'] : 0)) ?>">
    <label>Collection date<input type="date" name="collection_date" id="schedule_collection_date" value="<?= h($editable ? $editing['collection_date'] : $selectedDate) ?>" required></label>
    <div class="schedule-form-grid"><label>Start time<input type="time" name="start_time" id="schedule_start_time" value="<?= h($editable ? substr($editing['start_time'],0,5) : '06:00') ?>" required></label><label>End time<input type="time" name="end_time" id="schedule_end_time" value="<?= h($editable ? substr($editing['end_time'],0,5) : '10:00') ?>" required></label></div>
    <label>Coverage area<input type="text" name="coverage_area" id="schedule_coverage_area" maxlength="100" value="<?= h($editable ? ($editing['coverage_area'] ?? 'Barangay-wide') : 'Barangay-wide') ?>" required></label>
    <fieldset class="waste-picker"><legend>Waste types</legend><div class="waste-grid"><?php foreach (wasteTypes() as $key=>$type): ?><label class="waste-option"><input type="checkbox" name="waste_type[]" value="<?= h($key) ?>" class="schedule-waste-type" <?= $editable && in_array($key, parseWasteTypes($editing['waste_types']), true) ? 'checked' : '' ?>> <?= h($type['label']) ?></label><?php endforeach; ?></div></fieldset>
    <label>Notes<textarea name="notes" id="schedule_notes" rows="4" maxlength="255" required><?= h($editable ? $editing['notes'] : '') ?></textarea></label>
    <div class="action-row"><button type="submit" class="primary-btn">Save Draft</button><button type="button" class="secondary-btn" data-close-modal="schedule-modal">Cancel</button></div>
  </form>
  <?php if ($editable): ?><form method="post" class="schedule-delete-form"><input type="hidden" name="csrf_token" value="<?= h(csrfToken()) ?>"><input type="hidden" name="action" value="delete_schedule"><input type="hidden" name="schedule_id" value="<?= (int)$editing['schedule_id'] ?>"><button type="submit" class="danger-btn" onclick="return confirm('Delete this schedule?')">Delete Schedule</button></form><?php endif; ?>
</div></div>

<div id="outcome-modal" class="modal hidden"><div class="modal-card schedule-modal-card">
  <button type="button" class="resident-modal-close" data-close-modal="outcome-modal" aria-label="Close">×</button><h2>Record collection outcome</h2>
  <form method="post" id="outcome-form"><input type="hidden" name="csrf_token" value="<?= h(csrfToken()) ?>"><input type="hidden" name="action" value="record_outcome"><input type="hidden" name="schedule_id" id="outcome_schedule_id">
    <p id="outcome_schedule_summary" class="muted"></p><label>Outcome<select name="operational_status" id="operational_status" required><option value="Completed">Completed</option><option value="Postponed">Postponed</option><option value="Missed">Missed</option></select></label>
    <div id="postponed_fields" class="hidden"><label>Reason<input type="text" name="postponed_reason" id="postponed_reason" maxlength="255"></label><label>Rescheduled date<input type="date" name="rescheduled_date" id="rescheduled_date"></label></div>
    <p class="muted">Residents are notified by SMS when a collection is postponed or missed.</p><div class="action-row"><button type="submit" class="primary-btn">Save outcome</button><button type="button" class="secondary-btn" data-close-modal="outcome-modal">Cancel</button></div>
  </form>
</div></div>
<script>
document.addEventListener('DOMContentLoaded',()=>{
  const scheduleModal=document.getElementById('schedule-modal');
  document.querySelectorAll('[data-new-schedule]').forEach(button=>button.addEventListener('click',()=>{
    document.getElementById('schedule-form').reset(); document.getElementById('schedule_id').value='0';
    document.getElementById('schedule-modal-title').textContent='Add Schedule';
    document.getElementById('schedule_collection_date').value=<?= json_encode($selectedDate) ?>;
    document.querySelectorAll('.schedule-waste-type').forEach(input=>input.checked=false);
  }));
  document.querySelectorAll('[data-edit-schedule]').forEach(button=>button.addEventListener('click',()=>{
    const row=JSON.parse(button.dataset.editSchedule); const form=document.getElementById('schedule-form'); form.reset();
    document.getElementById('schedule_id').value=row.schedule_id; document.getElementById('schedule-modal-title').textContent='Edit Draft Schedule';
    document.getElementById('schedule_collection_date').value=row.collection_date; document.getElementById('schedule_start_time').value=String(row.start_time).slice(0,5);
    document.getElementById('schedule_end_time').value=String(row.end_time).slice(0,5); document.getElementById('schedule_coverage_area').value=row.coverage_area||'Barangay-wide';
    document.getElementById('schedule_notes').value=row.notes;
    const keys=String(row.waste_types||'').split(','); document.querySelectorAll('.schedule-waste-type').forEach(input=>input.checked=keys.includes(input.value));
    scheduleModal.classList.remove('hidden');
  }));
  const outcomeModal=document.getElementById('outcome-modal'), outcomeSelect=document.getElementById('operational_status'), postponed=document.getElementById('postponed_fields');
  function togglePostponed(){const active=outcomeSelect.value==='Postponed'; postponed.classList.toggle('hidden',!active); document.getElementById('postponed_reason').required=active; document.getElementById('rescheduled_date').required=active;}
  outcomeSelect.addEventListener('change',togglePostponed); togglePostponed();
  document.querySelectorAll('[data-outcome-schedule]').forEach(button=>button.addEventListener('click',()=>{
    const row=JSON.parse(button.dataset.outcomeSchedule); document.getElementById('outcome_schedule_id').value=row.schedule_id;
    document.getElementById('outcome_schedule_summary').textContent=new Date(row.collection_date+'T00:00:00').toLocaleDateString()+' · '+(row.coverage_area||'Barangay-wide');
    outcomeSelect.value='Completed'; togglePostponed(); outcomeModal.classList.remove('hidden');
  }));
  document.querySelectorAll('[data-close-modal]').forEach(button=>button.addEventListener('click',()=>document.getElementById(button.dataset.closeModal)?.classList.add('hidden')));
  [scheduleModal,outcomeModal].forEach(modal=>modal?.addEventListener('click',event=>{if(event.target===modal)modal.classList.add('hidden')}));
  <?php if ($editable): ?>scheduleModal.classList.remove('hidden');<?php endif; ?>
});
</script>
<?php generatePageFooter(true); ?>
