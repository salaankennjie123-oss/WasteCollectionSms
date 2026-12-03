<?php
require __DIR__ . '/config.php';

requireAdmin();
$page = 'dashboard';

$period = $_GET['period'] ?? '6';
$period = in_array($period, ['3', '6', '12'], true) ? (int) $period : 6;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    if (($_POST['action'] ?? '') === 'update_collection') {
        $scheduleId = (int) ($_POST['schedule_id'] ?? 0);
        $status = $_POST['operational_status'] ?? '';
        $allowed = ['Scheduled', 'Completed', 'Postponed', 'Missed'];
        $reason = trim($_POST['postponed_reason'] ?? '');
        $rescheduledDate = trim($_POST['rescheduled_date'] ?? '');

        if ($scheduleId < 1 || !in_array($status, $allowed, true)) {
            flash('Choose a valid collection status.');
        } elseif ($status === 'Postponed' && $reason === '') {
            flash('Add a reason when postponing a collection.');
        } else {
            query(
                "UPDATE schedules SET operational_status=?, postponed_reason=?, rescheduled_date=? WHERE schedule_id=?",
                [$status, $status === 'Postponed' ? $reason : '', $status === 'Postponed' && $rescheduledDate !== '' ? $rescheduledDate : null, $scheduleId]
            );
            logScheduleAction($scheduleId, 'collection_status', 'Collection status recorded as ' . $status . ($reason !== '' ? ': ' . $reason : ''));
            flash('Collection status updated. SMS activity does not change collection status.');
        }
        header('Location: performance.php?period=' . $period);
        exit;
    }
}

$stats = fetchOne(
    "SELECT COUNT(*) AS total,
        SUM(operational_status='Completed') AS completed,
        SUM(operational_status='Postponed') AS postponed,
        SUM(operational_status='Missed') AS missed,
        SUM(operational_status='Scheduled') AS scheduled
     FROM schedules WHERE collection_date >= DATE_SUB(CURDATE(), INTERVAL ? MONTH) AND collection_date <= CURDATE()",
    [$period]
) ?: [];
$total = (int) ($stats['total'] ?? 0);
$completed = (int) ($stats['completed'] ?? 0);
$completionRate = $total > 0 ? round($completed * 100 / $total) : 0;
$feedbackSummary = fetchOne(
    "SELECT COUNT(*) AS total, ROUND(AVG(rating) * 20) AS satisfaction,
        SUM(rating >= 4) AS positive, SUM(rating = 3) AS neutral, SUM(rating <= 2) AS negative
     FROM collection_feedback WHERE submitted_at >= DATE_SUB(CURDATE(), INTERVAL ? MONTH)",
    [$period]
) ?: [];
$feedbackTotal = (int) ($feedbackSummary['total'] ?? 0);
$feedbackByRating = query(
    "SELECT rating, COUNT(*) AS total FROM collection_feedback
     WHERE submitted_at >= DATE_SUB(CURDATE(), INTERVAL ? MONTH) GROUP BY rating ORDER BY rating",
    [$period]
);
$concerns = query(
    "SELECT concern_category, COUNT(*) AS total FROM collection_feedback
     WHERE concern_category <> '' AND submitted_at >= DATE_SUB(CURDATE(), INTERVAL ? MONTH)
     GROUP BY concern_category ORDER BY total DESC LIMIT 5",
    [$period]
);
$trendRows = query(
    "SELECT DATE_FORMAT(collection_date, '%Y-%m') AS month_key,
        SUM(operational_status='Completed') AS completed,
        SUM(operational_status='Postponed') AS postponed,
        SUM(operational_status='Missed') AS missed,
        COUNT(*) AS total
     FROM schedules WHERE collection_date >= DATE_FORMAT(DATE_SUB(CURDATE(), INTERVAL ? MONTH), '%Y-%m-01')
       AND collection_date <= LAST_DAY(CURDATE()) GROUP BY month_key ORDER BY month_key",
    [$period]
);
$trend = [];
foreach ($trendRows as $row) $trend[$row['month_key']] = $row;
$monthly = [];
for ($i = $period - 1; $i >= 0; $i--) {
    $key = date('Y-m', strtotime("first day of -$i month"));
    $monthly[] = ['label' => date('M', strtotime($key . '-01')), 'key' => $key, 'data' => $trend[$key] ?? ['completed'=>0,'postponed'=>0,'missed'=>0,'total'=>0]];
}
$todaySchedules = query("SELECT * FROM schedules WHERE collection_date = CURDATE() ORDER BY start_time");
$upcomingSchedules = query("SELECT * FROM schedules WHERE collection_date > CURDATE() AND status <> 'Draft' ORDER BY collection_date, start_time LIMIT 6");
$recent = query("SELECT s.*, (SELECT COUNT(*) FROM collection_feedback f WHERE f.schedule_id=s.schedule_id) AS feedback_count FROM schedules s WHERE s.collection_date <= CURDATE() ORDER BY s.collection_date DESC LIMIT 8");

// The current session must run the one-time migration before opening this dashboard.
generatePageHeader('Collection Performance', true);
?>
<section class="page-overview performance-intro">
    <p class="eyebrow">Operations overview · Barangay Talusan</p>
    <h1>Collection performance</h1>
    <p class="muted">Track what happened in the field and what residents experienced. Sending a notification never marks a collection complete.</p>
</section>
<div class="performance-toolbar">
    <form method="get" class="period-select"><label for="period">Reporting period</label><select name="period" id="period" onchange="this.form.submit()"><option value="3" <?= $period===3?'selected':'' ?>>Last 3 months</option><option value="6" <?= $period===6?'selected':'' ?>>Last 6 months</option><option value="12" <?= $period===12?'selected':'' ?>>Last 12 months</option></select></form>
    <a class="primary-btn" href="admin.php?p=schedules">Manage schedules</a>
</div>
<div class="stat-grid performance-stats">
    <article class="stat-card"><span>Completed collections</span><strong><?= $completed ?></strong><small>of <?= $total ?> scheduled in this period</small></article>
    <article class="stat-card"><span>Completion rate</span><strong><?= $completionRate ?>%</strong><small>Based on recorded collection outcomes</small></article>
    <article class="stat-card"><span>Postponed</span><strong><?= (int)($stats['postponed']??0) ?></strong><small>Reason and new date can be recorded</small></article>
    <article class="stat-card"><span>Missed</span><strong><?= (int)($stats['missed']??0) ?></strong><small>Awaiting an outcome: <?= (int)($stats['scheduled']??0) ?></small></article>
</div>
<div class="performance-grid">
    <section class="panel performance-panel">
        <div class="section-head"><div><h2>Collection outcomes</h2><p class="muted">Monthly count · last <?= $period ?> months</p></div></div>
        <div class="chart-legend"><span><i class="legend-dot completed-dot"></i>Completed</span><span><i class="legend-dot postponed-dot"></i>Postponed</span><span><i class="legend-dot missed-dot"></i>Missed</span></div>
        <?php $maxValue = 1; foreach ($monthly as $m) $maxValue = max($maxValue, (int)$m['data']['total']); ?>
        <div class="bar-chart" role="img" aria-label="Monthly scheduled collection outcomes">
            <?php foreach ($monthly as $m): $d=$m['data']; $h1=max(0,(int)$d['completed']*100/$maxValue); $h2=max(0,(int)$d['postponed']*100/$maxValue); $h3=max(0,(int)$d['missed']*100/$maxValue); ?>
                <div class="bar-column"><div class="bar-stack" title="<?= h($m['label']) ?>: <?= (int)$d['completed'] ?> completed, <?= (int)$d['postponed'] ?> postponed, <?= (int)$d['missed'] ?> missed"><span class="bar completed-bar" style="height:<?= $h1 ?>%"></span><span class="bar postponed-bar" style="height:<?= $h2 ?>%"></span><span class="bar missed-bar" style="height:<?= $h3 ?>%"></span></div><small><?= h($m['label']) ?></small><b><?= (int)$d['total'] ?></b></div>
            <?php endforeach; ?>
        </div>
        <?php if ($total === 0): ?><p class="muted chart-empty">No collection outcomes recorded for this period yet.</p><?php endif; ?>
    </section>
    <section class="panel feedback-panel">
        <div class="section-head"><div><h2>Resident feedback</h2><p class="muted">Responses linked to their collection schedule</p></div></div>
        <div class="satisfaction-score"><strong><?= $feedbackTotal ? (int)($feedbackSummary['satisfaction']??0).'%' : '—' ?></strong><span>Overall satisfaction<br><?= $feedbackTotal ?> responses</span></div>
        <div class="feedback-counts"><div><b><?= (int)($feedbackSummary['positive']??0) ?></b><span>Positive</span></div><div><b><?= (int)($feedbackSummary['neutral']??0) ?></b><span>Neutral</span></div><div><b><?= (int)($feedbackSummary['negative']??0) ?></b><span>Needs attention</span></div></div>
        <div class="rating-bars">
            <?php for($rating=5;$rating>=1;$rating--): $count=0; foreach($feedbackByRating as $r) if((int)$r['rating']===$rating) $count=(int)$r['total']; $width=$feedbackTotal?round($count*100/$feedbackTotal):0; ?>
            <div class="rating-row"><span><?= $rating ?> stars</span><div class="rating-track"><i style="width:<?= $width ?>%"></i></div><b><?= $count ?></b></div><?php endfor; ?>
        </div>
        <?php if ($feedbackTotal===0): ?><p class="muted">Feedback analytics will appear once residents submit feedback.</p><?php endif; ?>
    </section>
</div>
<div class="performance-grid schedule-monitor-grid">
    <section class="panel"><div class="section-head"><div><h2>Today’s collection schedule</h2><p class="muted">Record an outcome after checking with the collection team.</p></div></div>
        <?php if($todaySchedules): foreach($todaySchedules as $s): ?><div class="monitor-row"><div class="monitor-main"><strong><?= h(fmtTime($s['start_time'])) ?> – <?= h(fmtTime($s['end_time'])) ?></strong><span><?= h($s['coverage_area'] ?: 'Barangay-wide') ?> · <?= h($s['notes']) ?></span><span class="status-badge status-<?= strtolower($s['operational_status']) ?>"><?= h($s['operational_status']) ?></span></div><form method="post" class="outcome-form"><input type="hidden" name="csrf_token" value="<?= h(csrfToken()) ?>"><input type="hidden" name="action" value="update_collection"><input type="hidden" name="schedule_id" value="<?= (int)$s['schedule_id'] ?>"><select name="operational_status" aria-label="Collection outcome"><option <?= $s['operational_status']==='Scheduled'?'selected':'' ?>>Scheduled</option><option <?= $s['operational_status']==='Completed'?'selected':'' ?>>Completed</option><option <?= $s['operational_status']==='Postponed'?'selected':'' ?>>Postponed</option><option <?= $s['operational_status']==='Missed'?'selected':'' ?>>Missed</option></select><input name="postponed_reason" placeholder="Postponement reason" value="<?= h($s['postponed_reason']??'') ?>"><input type="date" name="rescheduled_date" value="<?= h($s['rescheduled_date']??'') ?>" aria-label="Rescheduled date"><button class="secondary-btn small">Save outcome</button></form></div><?php endforeach; else: ?><p class="muted">No collections scheduled for today.</p><?php endif; ?>
    </section>
    <section class="panel"><div class="section-head"><div><h2>Upcoming collections</h2><p class="muted">Published schedules · next 6</p></div></div>
        <?php if($upcomingSchedules): foreach($upcomingSchedules as $s): ?><div class="list-row"><div><strong><?= h(date('D, M j',strtotime($s['collection_date']))) ?></strong><small><?= h(fmtTime($s['start_time'])) ?> – <?= h(fmtTime($s['end_time'])) ?> · <?= h($s['coverage_area']?:'Barangay-wide') ?></small></div><span class="status-badge status-scheduled">Scheduled</span></div><?php endforeach; else: ?><p class="muted">No upcoming published collections.</p><?php endif; ?>
    </section>
</div>
<div class="performance-grid">
    <section class="panel"><div class="section-head"><div><h2>Resident concerns</h2><p class="muted">Most frequently selected topics</p></div></div>
        <?php if($concerns): foreach($concerns as $c): ?><div class="concern-row"><span><?= h($c['concern_category']) ?></span><b><?= (int)$c['total'] ?></b></div><?php endforeach; else: ?><p class="muted">No recurring concerns have been reported yet.</p><?php endif; ?>
        <a href="feedback.php" class="secondary-btn small">Resident feedback form</a>
    </section>
    <section class="panel"><div class="section-head"><div><h2>Recent collection records</h2><p class="muted">Update an outcome only after verifying the field activity.</p></div></div>
        <?php if($recent): foreach($recent as $s): ?><div class="list-row"><div><strong><?= h(date('M j, Y',strtotime($s['collection_date']))) ?> · <?= h($s['coverage_area']?:'Barangay-wide') ?></strong><small><?= (int)$s['feedback_count'] ?> feedback responses</small></div><span class="status-badge status-<?= strtolower($s['operational_status']) ?>"><?= h($s['operational_status']) ?></span></div><?php endforeach; else: ?><p class="muted">Collection records will appear here.</p><?php endif; ?>
    </section>
</div>
<p class="muted dashboard-note">Notification logs remain available under SMS Delivery Log. “Submitted” or “sent” describes gateway processing only; it is not proof of receipt, reading, or collection completion.</p>
<?php generatePageFooter(true); ?>
