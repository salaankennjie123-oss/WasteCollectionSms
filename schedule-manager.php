<?php
require __DIR__ . '/config.php';
requireAdmin();

$page = 'schedules';

function ensureScheduleMonitoringColumns(): void
{
    try {
        $columns = query('SHOW COLUMNS FROM schedules');
        $names = array_column($columns, 'Field');
        if (!in_array('coverage_area', $names, true)) {
            query("ALTER TABLE schedules ADD COLUMN coverage_area VARCHAR(100) NOT NULL DEFAULT 'Barangay-wide'");
        }
        if (!in_array('operational_status', $names, true)) {
            query("ALTER TABLE schedules ADD COLUMN operational_status ENUM('Scheduled','Completed','Postponed','Missed') NOT NULL DEFAULT 'Scheduled' AFTER status");
        }
        if (!in_array('postponed_reason', $names, true)) {
            query("ALTER TABLE schedules ADD COLUMN postponed_reason VARCHAR(255) NOT NULL DEFAULT ''");
        }
        if (!in_array('rescheduled_date', $names, true)) {
            query('ALTER TABLE schedules ADD COLUMN rescheduled_date DATE NULL');
        }
    } catch (Throwable $e) {}
}
ensureScheduleMonitoringColumns();

$search = trim($_GET['q'] ?? '');
$view = in_array($_GET['view'] ?? '', ['month', 'week', 'list'], true) ? $_GET['view'] : 'month';
$selectedDate = trim($_GET['date'] ?? date('Y-m-d'));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $selectedDate) || strtotime($selectedDate) === false) {
    $selectedDate = date('Y-m-d');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'save_schedule') {
        $scheduleId = (int)($_POST['schedule_id'] ?? 0);
        $date = trim($_POST['collection_date'] ?? '');
        $start = trim($_POST['start_time'] ?? '');
        $end = trim($_POST['end_time'] ?? '');
        $area = trim($_POST['coverage_area'] ?? 'Barangay-wide');
        $notes = trim($_POST['notes'] ?? '');
        $wasteTypes = implode(',', parseWasteTypes($_POST['waste_type'] ?? []));
        $status = in_array($_POST['status'] ?? 'Draft', ['Draft', 'Active'], true) ? $_POST['status'] : 'Draft';

        if ($date === '' || $start === '' || $end === '' || $area === '' || $notes === '' || $wasteTypes === '') {
            flash('Complete all required schedule fields and choose at least one waste type.');
        } elseif (strtotime($date) < strtotime(date('Y-m-d'))) {
            flash('Past dates are not allowed. Please choose today or a future date.');
        } elseif ($start >= $end) {
            flash('End time must be later than the start time.');
        } else {
            if ($scheduleId > 0) {
                query("UPDATE schedules SET collection_date=?,start_time=?,end_time=?,coverage_area=?,notes=?,waste_types=?,status=? WHERE schedule_id=?", [$date,$start,$end,$area,$notes,$wasteTypes,$status,$scheduleId]);
                logScheduleAction($scheduleId, 'updated', 'Schedule updated.');
                flash('Schedule updated.');
            } else {
                $scheduleId = (int)query("INSERT INTO schedules (collection_date,start_time,end_time,coverage_area,notes,waste_types,status,operational_status,created_by) VALUES (?,?,?,?,?,?,?, 'Scheduled', ?)", [$date,$start,$end,$area,$notes,$wasteTypes,$status,currentAdmin()['admin_id']], true);
                logScheduleAction($scheduleId, 'created', 'Schedule created.');
                flash('Schedule created.');
            }

            if ($status === 'Active') {
                $gateway = new MockSmsGateway(SMS_FAIL_RATE);
                $sms = new SmsNotification($gateway);
                $recipients = $sms->compileRecipients();
                $message = 'Barangay Talusan: Waste collection on ' . date('F j', strtotime($date)) . ' from ' . fmtTime($start) . ' to ' . fmtTime($end) . ' in ' . $area . '. Waste: ' . wasteTypeLabels($wasteTypes) . '.';
                $sms->sendBatch($recipients, $message, $scheduleId, null);
                logScheduleAction($scheduleId, 'published', 'Published and notification submissions sent to residents.');
                flash('Schedule published and SMS submissions processed.');
            }
        }
        header('Location: schedule-manager.php?view=' . $view . '&date=' . $selectedDate); exit;
    }

    if ($action === 'delete_schedule') {
        $scheduleId = (int)($_POST['schedule_id'] ?? 0);
        if ($scheduleId > 0) {
            try {
                query('DELETE FROM sms_logs WHERE schedule_id=?', [$scheduleId]);
                query('DELETE FROM schedule_logs WHERE schedule_id=?', [$scheduleId]);
                query('DELETE FROM schedules WHERE schedule_id=?', [$scheduleId]);
                flash('Schedule deleted.');
            } catch (Throwable $e) { flash('Unable to delete schedule.'); }
        }
        header('Location: schedule-manager.php?view=' . $view . '&date=' . $selectedDate); exit;
    }
}

$monthStart = date('Y-m-01', strtotime($selectedDate));
$monthEnd = date('Y-m-t', strtotime($selectedDate));
$weekStart = date('Y-m-d', strtotime('monday this week', strtotime($selectedDate)));
$weekEnd = date('Y-m-d', strtotime('+6 days', strtotime($weekStart)));

if ($search !== '') {
    $rows = query("SELECT * FROM schedules WHERE collection_date LIKE ? OR notes LIKE ? OR waste_types LIKE ? OR coverage_area LIKE ? ORDER BY collection_date DESC,start_time ASC", ["%$search%","%$search%","%$search%","%$search%"]);
} elseif ($view === 'week') {
    $rows = query('SELECT * FROM schedules WHERE collection_date BETWEEN ? AND ? ORDER BY collection_date ASC,start_time ASC', [$weekStart,$weekEnd]);
} elseif ($view === 'list') {
    $rows = query('SELECT * FROM schedules ORDER BY collection_date DESC,start_time ASC');
} else {
    $rows = query('SELECT * FROM schedules WHERE collection_date BETWEEN ? AND ? ORDER BY collection_date ASC,start_time ASC', [$monthStart,$monthEnd]);
}

$editId = (int)($_GET['schedule_id'] ?? 0);
$editing = $editId ? fetchOne('SELECT * FROM schedules WHERE schedule_id=?', [$editId]) : null;

generatePageHeader('Manage Schedule', true);
echo '<link rel="stylesheet" href="schedule-manager.css">';
?>

<section class="schedule-page-head">
  <div>
    <p class="eyebrow">Schedule management</p>
    <h1>Waste collection schedule</h1>
    <p class="muted">Create, publish, view, edit, and manage collection schedules.</p>
  </div>
  <button type="button" class="primary-btn" data-open-modal="schedule-modal" data-new-schedule>＋ Add Schedule</button>
</section>

<div class="schedule-toolbar">
  <div class="schedule-view-tabs">
    <a class="<?= $view==='month'?'active':'' ?>" href="schedule-manager.php?view=month&amp;date=<?= h($selectedDate) ?>">Month</a>
    <a class="<?= $view==='week'?'active':'' ?>" href="schedule-manager.php?view=week&amp;date=<?= h($selectedDate) ?>">Week</a>
    <a class="<?= $view==='list'?'active':'' ?>" href="schedule-manager.php?view=list&amp;date=<?= h($selectedDate) ?>">List</a>
  </div>
  <form method="get" class="schedule-search">
    <input type="hidden" name="view" value="<?= h($view) ?>">
    <input type="hidden" name="date" value="<?= h($selectedDate) ?>">
    <input type="search" name="q" value="<?= h($search) ?>" placeholder="Search schedules">
  </form>
</div>

<?php if ($search !== ''): ?>
  <div class="panel schedule-list-panel">
    <h2>Search results</h2>
    <?php if ($rows): foreach ($rows as $row): ?>
      <div class="schedule-list-row">
        <div><strong><?= h(date('M j, Y', strtotime($row['collection_date']))) ?></strong><small><?= h(fmtTime($row['start_time'])) ?> – <?= h(fmtTime($row['end_time'])) ?> · <?= h($row['coverage_area'] ?? 'Barangay-wide') ?></small></div>
        <?= wasteChips($row['waste_types']) ?><button type="button" class="secondary-btn small" data-edit-schedule='<?= h(json_encode($row, JSON_HEX_APOS | JSON_HEX_QUOT)) ?>'>Edit</button>
      </div>
    <?php endforeach; else: ?><p class="muted">No schedules match your search.</p><?php endif; ?>
  </div>
<?php elseif ($view === 'list'): ?>
  <div class="panel schedule-list-panel"><h2>All schedules</h2><?php if ($rows): foreach ($rows as $row): ?><div class="schedule-list-row"><div><strong><?= h(date('M j, Y', strtotime($row['collection_date']))) ?></strong><small><?= h(fmtTime($row['start_time'])) ?> – <?= h(fmtTime($row['end_time'])) ?> · <?= h($row['coverage_area'] ?? 'Barangay-wide') ?></small></div><?= wasteChips($row['waste_types']) ?><span class="status-badge <?= $row['status']==='Active'?'status-active':'status-draft' ?>"><?= h($row['status']) ?></span><button type="button" class="secondary-btn small" data-edit-schedule='<?= h(json_encode($row, JSON_HEX_APOS | JSON_HEX_QUOT)) ?>'>Edit</button></div><?php endforeach; else:?><p class="muted">No schedules found.</p><?php endif;?></div>
<?php else: ?>
  <div class="schedule-calendar-head"><strong><?= h($view==='week' ? 'Week of '.$weekStart : date('F Y', strtotime($monthStart))) ?></strong><div><a class="secondary-btn small" href="schedule-manager.php?view=<?= h($view) ?>&amp;date=<?= h(date('Y-m-d', strtotime($view==='week'?'-7 days':'-1 month', strtotime($selectedDate)))) ?>">← Previous</a><a class="secondary-btn small" href="schedule-manager.php?view=<?= h($view) ?>&amp;date=<?= h(date('Y-m-d')) ?>">Today</a><a class="secondary-btn small" href="schedule-manager.php?view=<?= h($view) ?>&amp;date=<?= h(date('Y-m-d', strtotime($view==='week'?'+7 days':'+1 month', strtotime($selectedDate)))) ?>">Next →</a></div></div>
  <?php
  if ($view === 'week') {
      echo '<div class="schedule-week-grid">';
      for ($i=0;$i<7;$i++) { $day=date('Y-m-d', strtotime("+$i days", strtotime($weekStart))); echo '<section class="schedule-day"><h3>'.h(date('D, M j',strtotime($day))).'</h3>'; foreach($rows as$row){if($row['collection_date']!==$day)continue;echo'<button type="button" class="schedule-event" data-edit-schedule="'.h(json_encode($row,JSON_HEX_APOS|JSON_HEX_QUOT)).'"><strong>'.h($row['coverage_area']??'Barangay-wide').'</strong><small>'.h(fmtTime($row['start_time'])).'</small><span>'.$row['waste_types'].'</span></button>'; } echo'</section>'; }
      echo '</div>';
  } else {
      $firstDow=(int)date('w',strtotime($monthStart)); $daysInMonth=(int)date('t',strtotime($monthStart));
      echo '<div class="schedule-month-grid">'; foreach(['Sun','Mon','Tue','Wed','Thu','Fri','Sat'] as$label)echo'<div class="schedule-weekday">'.h($label).'</div>'; for($i=0;$i<$firstDow;$i++)echo'<div class="schedule-day outside"></div>'; for($dayNum=1;$dayNum<=$daysInMonth;$dayNum++){ $day=sprintf('%04d-%02d-%02d',date('Y',strtotime($monthStart)),date('m',strtotime($monthStart)), $dayNum); echo'<section class="schedule-day'.($day===date('Y-m-d')?' today':'').'"><h3>'.h((string)$dayNum).'</h3>'; foreach($rows as$row){if($row['collection_date']!==$day)continue;echo'<button type="button" class="schedule-event" data-edit-schedule="'.h(json_encode($row,JSON_HEX_APOS|JSON_HEX_QUOT)).'"><strong>'.h($row['coverage_area']??'Barangay-wide').'</strong><small>'.h(fmtTime($row['start_time'])).'</small></button>'; } echo'</section>'; } echo'</div>';
  }
  ?>
<?php endif; ?>

<div id="schedule-modal" class="modal hidden">
  <div class="modal-card schedule-modal-card">
    <button type="button" class="resident-modal-close" data-close-modal="schedule-modal" aria-label="Close">×</button>
    <h2 id="schedule-modal-title">Add Schedule</h2>
    <form method="post" id="schedule-form">
      <input type="hidden" name="csrf_token" value="<?= h(csrfToken()) ?>">
      <input type="hidden" name="action" value="save_schedule">
      <input type="hidden" name="schedule_id" id="schedule_id" value="<?= h((string)($editing['schedule_id']??0)) ?>">
      <label>Collection date<input type="date" name="collection_date" id="schedule_collection_date" value="<?= h($editing['collection_date']??$selectedDate) ?>" required></label>
      <div class="schedule-form-grid"><label>Start time<input type="time" name="start_time" id="schedule_start_time" value="<?= h(substr($editing['start_time']??'06:00',0,5)) ?>" required></label><label>End time<input type="time" name="end_time" id="schedule_end_time" value="<?= h(substr($editing['end_time']??'10:00',0,5)) ?>" required></label></div>
      <label>Coverage area<input type="text" name="coverage_area" id="schedule_coverage_area" value="<?= h($editing['coverage_area']??'Barangay-wide') ?>" required></label>
      <fieldset class="waste-picker"><legend>Waste types</legend><div class="waste-grid"><label class="waste-option"><input type="checkbox" name="waste_type[]" value="plastic"> Plastic</label><label class="waste-option"><input type="checkbox" name="waste_type[]" value="paper"> Paper</label><label class="waste-option"><input type="checkbox" name="waste_type[]" value="ewaste"> E-waste / metal</label><label class="waste-option"><input type="checkbox" name="waste_type[]" value="organic"> Organic</label><label class="waste-option"><input type="checkbox" name="waste_type[]" value="hazardous"> Hazardous</label><label class="waste-option"><input type="checkbox" name="waste_type[]" value="glass"> Glass</label></div></fieldset>
      <label>Notes<textarea name="notes" id="schedule_notes" rows="4" required><?= h($editing['notes']??'') ?></textarea></label>
      <label>Status<select name="status" id="schedule_status"><option value="Draft" <?= (($editing['status']??'Draft')==='Draft')?'selected':'' ?>>Draft</option><option value="Active" <?= (($editing['status']??'Draft')==='Active')?'selected':'' ?>>Published / Active</option></select></label>
      <div class="action-row"><button type="submit" class="primary-btn">Save Schedule</button><button type="button" class="secondary-btn" data-close-modal="schedule-modal">Cancel</button></div>
    </form>
    <?php if($editing): ?><form method="post" class="schedule-delete-form"><input type="hidden" name="csrf_token" value="<?= h(csrfToken()) ?>"><input type="hidden" name="action" value="delete_schedule"><input type="hidden" name="schedule_id" value="<?= (int)$editing['schedule_id'] ?>"><button type="submit" class="danger-btn" onclick="return confirm('Delete this schedule?')">Delete Schedule</button></form><?php endif; ?>
  </div>
</div>

<?php generatePageFooter(true); ?>
