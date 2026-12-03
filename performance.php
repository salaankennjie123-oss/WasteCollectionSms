<?php
require __DIR__ . '/config.php';
requireAdmin();

$page = 'dashboard';

function ensureCollectionMonitoringSchema(): void
{
    try {
        $cols = query("SHOW COLUMNS FROM schedules");
        $names = array_column($cols, 'Field');
        if (!in_array('coverage_area', $names, true)) query("ALTER TABLE schedules ADD COLUMN coverage_area VARCHAR(100) NOT NULL DEFAULT 'Barangay-wide' AFTER waste_types");
        if (!in_array('operational_status', $names, true)) query("ALTER TABLE schedules ADD COLUMN operational_status ENUM('Scheduled','Completed','Postponed','Missed') NOT NULL DEFAULT 'Scheduled' AFTER coverage_area");
        if (!in_array('postponed_reason', $names, true)) query("ALTER TABLE schedules ADD COLUMN postponed_reason VARCHAR(255) NOT NULL DEFAULT '' AFTER operational_status");
        if (!in_array('rescheduled_date', $names, true)) query("ALTER TABLE schedules ADD COLUMN rescheduled_date DATE NULL AFTER postponed_reason");

        query("CREATE TABLE IF NOT EXISTS collection_feedback (
            feedback_id INT AUTO_INCREMENT PRIMARY KEY,
            schedule_id INT NOT NULL,
            resident_id INT NULL,
            sitio VARCHAR(100) NOT NULL,
            rating TINYINT UNSIGNED NOT NULL,
            satisfaction ENUM('Positive','Neutral','Negative') NOT NULL,
            concern_category VARCHAR(100) NOT NULL DEFAULT '',
            comments TEXT NOT NULL,
            submitted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_feedback_schedule (schedule_id),
            INDEX idx_feedback_submitted (submitted_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (Throwable $e) {
        // The page will show a clear setup warning instead of a generic database error.
    }
}
ensureCollectionMonitoringSchema();

$period = in_array($_GET['period'] ?? '', ['3','6','12'], true) ? (int)$_GET['period'] : 6;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    if (($_POST['action'] ?? '') === 'update_collection') {
        $id = (int)($_POST['schedule_id'] ?? 0);
        $status = $_POST['operational_status'] ?? '';
        $allowed = ['Scheduled','Completed','Postponed','Missed'];
        $reason = trim($_POST['postponed_reason'] ?? '');
        $date = trim($_POST['rescheduled_date'] ?? '');
        if ($id < 1 || !in_array($status, $allowed, true)) {
            flash('Choose a valid collection outcome.');
        } elseif ($status === 'Postponed' && $reason === '') {
            flash('A postponement reason is required.');
        } else {
            query("UPDATE schedules SET operational_status=?, postponed_reason=?, rescheduled_date=?, status=? WHERE schedule_id=?", [
                $status,
                $status === 'Postponed' ? $reason : '',
                $status === 'Postponed' && $date !== '' ? $date : null,
                $status === 'Completed' ? 'Done' : ($status === 'Postponed' ? 'Active' : 'Active'),
                $id
            ]);
            logScheduleAction($id, 'collection_status', 'Collection outcome recorded as ' . $status . ($reason !== '' ? ': ' . $reason : ''));
            flash('Collection outcome updated. Notification submission is separate from collection status.');
        }
        header('Location: performance.php?period=' . $period);
        exit;
    }
}

$stats = fetchOne("SELECT COUNT(*) total,
 SUM(operational_status='Completed') completed,
 SUM(operational_status='Postponed') postponed,
 SUM(operational_status='Missed') missed,
 SUM(operational_status='Scheduled') scheduled
 FROM schedules
 WHERE collection_date >= DATE_SUB(CURDATE(), INTERVAL ? MONTH)
 AND collection_date <= CURDATE()", [$period]) ?: [];
$total = (int)($stats['total'] ?? 0);
$completed = (int)($stats['completed'] ?? 0);
$postponed = (int)($stats['postponed'] ?? 0);
$missed = (int)($stats['missed'] ?? 0);
$scheduled = (int)($stats['scheduled'] ?? 0);
$completionRate = $total > 0 ? round($completed * 100 / $total) : 0;

$feedbackSummary = fetchOne("SELECT COUNT(*) total,
 ROUND(AVG(rating)*20) satisfaction,
 SUM(rating>=4) positive,
 SUM(rating=3) neutral,
 SUM(rating<=2) negative
 FROM collection_feedback
 WHERE submitted_at >= DATE_SUB(CURDATE(), INTERVAL ? MONTH)", [$period]) ?: [];
$feedbackTotal = (int)($feedbackSummary['total'] ?? 0);
$ratingRows = query("SELECT rating,COUNT(*) total FROM collection_feedback WHERE submitted_at >= DATE_SUB(CURDATE(), INTERVAL ? MONTH) GROUP BY rating", [$period]);
$concerns = query("SELECT concern_category,COUNT(*) total FROM collection_feedback WHERE concern_category<>'' AND submitted_at >= DATE_SUB(CURDATE(), INTERVAL ? MONTH) GROUP BY concern_category ORDER BY total DESC LIMIT 5", [$period]);

$trendRows = query("SELECT DATE_FORMAT(collection_date,'%Y-%m') month_key,
 SUM(operational_status='Completed') completed,
 SUM(operational_status='Postponed') postponed,
 SUM(operational_status='Missed') missed,
 COUNT(*) total
 FROM schedules
 WHERE collection_date >= DATE_FORMAT(DATE_SUB(CURDATE(),INTERVAL ? MONTH),'%Y-%m-01')
 AND collection_date<=CURDATE()
 GROUP BY month_key ORDER BY month_key", [$period]);
$trend = [];
foreach ($trendRows as $row) $trend[$row['month_key']] = $row;
$months=[];
for($i=$period-1;$i>=0;$i--){$key=date('Y-m',strtotime("first day of -$i month"));$months[]=['label'=>date('M',strtotime($key.'-01')),'data'=>$trend[$key]??['completed'=>0,'postponed'=>0,'missed'=>0,'total'=>0]];}

$today = query("SELECT * FROM schedules WHERE collection_date=CURDATE() ORDER BY start_time");
$upcoming = query("SELECT * FROM schedules WHERE collection_date>CURDATE() AND status<> 'Draft' ORDER BY collection_date,start_time LIMIT 6");
$recent = query("SELECT s.*,(SELECT COUNT(*) FROM collection_feedback f WHERE f.schedule_id=s.schedule_id) feedback_count FROM schedules s WHERE collection_date<=CURDATE() ORDER BY collection_date DESC LIMIT 8");

$feedbackByRating=[];
foreach($ratingRows as $r)$feedbackByRating[(int)$r['rating']]=(int)$r['total'];

generatePageHeader('Collection Performance', true);
echo '<link rel="stylesheet" href="performance.css">';
?>
<section class="page-overview performance-intro">
  <p class="eyebrow">Operations overview · Barangay Talusan</p>
  <h1>Collection performance</h1>
  <p class="muted">Track recorded field outcomes and resident experience. SMS submission does not mark a collection complete.</p>
</section>
<div class="performance-toolbar">
  <form method="get" class="period-select"><label for="period">Reporting period</label><select id="period" name="period" onchange="this.form.submit()"><option value="3" <?= $period===3?'selected':'' ?>>Last 3 months</option><option value="6" <?= $period===6?'selected':'' ?>>Last 6 months</option><option value="12" <?= $period===12?'selected':'' ?>>Last 12 months</option></select></form>
  <a class="primary-btn" href="admin.php?p=schedules">Manage schedule</a>
</div>
<div class="stat-grid performance-stats">
  <article class="stat-card"><span>Completed collections</span><strong><?= $completed ?></strong><small>of <?= $total ?> records in this period</small></article>
  <article class="stat-card"><span>Completion rate</span><strong><?= $completionRate ?>%</strong><small>Recorded completed ÷ scheduled records</small></article>
  <article class="stat-card"><span>Postponed</span><strong><?= $postponed ?></strong><small>Reasons and reschedule dates can be recorded</small></article>
  <article class="stat-card"><span>Missed</span><strong><?= $missed ?></strong><small><?= $scheduled ?> still scheduled or awaiting update</small></article>
</div>
<div class="performance-grid">
  <section class="panel"><div class="section-head"><div><h2>Collection outcomes</h2><p class="muted">Monthly records · last <?= $period ?> months</p></div></div>
    <div class="chart-legend"><span><i class="completed-dot"></i>Completed</span><span><i class="postponed-dot"></i>Postponed</span><span><i class="missed-dot"></i>Missed</span></div>
    <?php $max=1;foreach($months as $m)$max=max($max,(int)$m['data']['total']); ?>
    <div class="bar-chart" role="img" aria-label="Monthly collection outcomes">
      <?php foreach($months as $m):$d=$m['data'];$heights=[(int)$d['completed']*100/$max,(int)$d['postponed']*100/$max,(int)$d['missed']*100/$max]; ?>
      <div class="bar-column"><div class="bar-stack" title="<?= h($m['label'].': '.$d['completed'].' completed, '.$d['postponed'].' postponed, '.$d['missed'].' missed') ?>"><span class="bar completed-bar" style="height:<?= $heights[0] ?>%"></span><span class="bar postponed-bar" style="height:<?= $heights[1] ?>%"></span><span class="bar missed-bar" style="height:<?= $heights[2] ?>%"></span></div><small><?= h($m['label']) ?></small><b><?= (int)$d['total'] ?></b></div>
      <?php endforeach; ?>
    </div>
  </section>
  <section class="panel"><div class="section-head"><div><h2>Resident satisfaction</h2><p class="muted">Schedule-linked feedback</p></div></div>
    <div class="satisfaction-score"><strong><?= $feedbackTotal?(int)($feedbackSummary['satisfaction']??0).'%':'—' ?></strong><span>Overall satisfaction<br><?= $feedbackTotal ?> responses</span></div>
    <div class="feedback-counts"><div><b><?= (int)($feedbackSummary['positive']??0) ?></b><span>Positive</span></div><div><b><?= (int)($feedbackSummary['neutral']??0) ?></b><span>Neutral</span></div><div><b><?= (int)($feedbackSummary['negative']??0) ?></b><span>Needs attention</span></div></div>
    <div class="rating-bars"><?php for($r=5;$r>=1;$r--):$count=$feedbackByRating[$r]??0;$width=$feedbackTotal?round($count*100/$feedbackTotal):0; ?><div class="rating-row"><span><?= $r ?> stars</span><div class="rating-track"><i style="width:<?= $width ?>%"></i></div><b><?= $count ?></b></div><?php endfor; ?></div>
  </section>
</div>
<div class="performance-grid">
  <section class="panel"><div class="section-head"><div><h2>Today’s collection schedule</h2><p class="muted">Record the outcome after field verification.</p></div></div>
    <?php if($today):foreach($today as$s): ?><div class="monitor-row"><div class="monitor-main"><strong><?= h(fmtTime($s['start_time'])) ?>–<?= h(fmtTime($s['end_time'])) ?></strong><span><?= h($s['coverage_area']??'Barangay-wide') ?> · <?= h($s['notes']) ?></span><span class="status-badge status-<?= strtolower($s['operational_status']) ?>"><?= h($s['operational_status']) ?></span></div><form method="post" class="outcome-form"><input type="hidden" name="csrf_token" value="<?= h(csrfToken()) ?>"><input type="hidden" name="action" value="update_collection"><input type="hidden" name="schedule_id" value="<?= (int)$s['schedule_id'] ?>"><select name="operational_status"><option>Scheduled</option><option <?= $s['operational_status']==='Completed'?'selected':'' ?>>Completed</option><option <?= $s['operational_status']==='Postponed'?'selected':'' ?>>Postponed</option><option <?= $s['operational_status']==='Missed'?'selected':'' ?>>Missed</option></select><input name="postponed_reason" value="<?= h($s['postponed_reason']??'') ?>" placeholder="Postponement reason"><input type="date" name="rescheduled_date" value="<?= h($s['rescheduled_date']??'') ?>" aria-label="Rescheduled date"><button class="secondary-btn small">Save outcome</button></form></div><?php endforeach;else: ?><p class="muted">No collection is scheduled for today.</p><?php endif;?>
  </section>
  <section class="panel"><div class="section-head"><div><h2>Upcoming collections</h2><p class="muted">Published schedules · next 6</p></div></div>
    <?php if($upcoming):foreach($upcoming as$s): ?><div class="list-row"><div><strong><?= h(date('D, M j',strtotime($s['collection_date']))) ?></strong><small><?= h(fmtTime($s['start_time'])) ?>–<?= h(fmtTime($s['end_time'])) ?> · <?= h($s['coverage_area']??'Barangay-wide') ?></small></div><span class="status-badge status-scheduled">Scheduled</span></div><?php endforeach;else:?><p class="muted">No upcoming published collections.</p><?php endif;?>
  </section>
</div>
<div class="performance-grid">
  <section class="panel"><div class="section-head"><div><h2>Frequently reported concerns</h2><p class="muted">Most common feedback topics</p></div></div><?php if($concerns):foreach($concerns as$c): ?><div class="concern-row"><span><?= h($c['concern_category']) ?></span><b><?= (int)$c['total'] ?></b></div><?php endforeach;else:?><p class="muted">No concerns have been reported yet.</p><?php endif;?></section>
  <section class="panel"><div class="section-head"><div><h2>Recent collection records</h2><p class="muted">Feedback and recorded outcomes</p></div></div><?php if($recent):foreach($recent as$s): ?><div class="list-row"><div><strong><?= h(date('M j, Y',strtotime($s['collection_date']))) ?> · <?= h($s['coverage_area']??'Barangay-wide') ?></strong><small><?= (int)$s['feedback_count'] ?> feedback responses</small></div><span class="status-badge status-<?= strtolower($s['operational_status']) ?>"><?= h($s['operational_status']) ?></span></div><?php endforeach;else:?><p class="muted">No collection records are available.</p><?php endif;?></section>
</div>
<p class="muted dashboard-note">SMS delivery logs are secondary. A gateway “submitted” or “sent” status does not confirm receipt, reading, or collection completion.</p>
<?php generatePageFooter(true); ?>
