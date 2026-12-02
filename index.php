<?php
require __DIR__ . '/config.php';

$selectedMonth = $_GET['m'] ?? date('Y-m');
if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', (string) $selectedMonth)) {
    $selectedMonth = date('Y-m');
}

$nextSchedule = getNextSchedule();
$upcoming = getUpcomingSchedules();

$calendarRows = query(
    "SELECT * FROM schedules WHERE status = 'Active' AND DATE_FORMAT(collection_date, '%Y-%m') = ? ORDER BY collection_date ASC, start_time ASC",
    [$selectedMonth]
);

$calendarMap = [];
foreach ($calendarRows as $row) {
    $calendarMap[$row['collection_date']][] = $row;
}

$activeCount = getActiveScheduleCount();

generatePageHeader('Waste Collection Schedule', false, 'live-page');
?>

<section class="hero">
    <div class="hero-copy">
        <p class="pill">Talusan, Balingasag, Misamis Oriental</p>
        <h1>Collection day, made clear.</h1>
        <p class="hero-sub">See when the truck comes and which waste to set out. You get a text the moment the schedule changes, so no smartphone is needed.</p>
        <div class="hero-actions">
            <a href="#schedule" class="primary-btn">See the schedule</a>
            <a href="#guide" class="ghost-btn">Waste guide</a>
        </div>
    </div>

    <div class="hero-visual">
        <div class="device">
            <img src="logo.png" alt="Official seal of Talusan, Balingasag, Misamis Oriental">
        </div>
    </div>

    <div class="hero-stats">
        <div class="stat-item">
            <strong><?= h($activeCount) ?></strong>
            <span>Upcoming collections</span>
        </div>
        <div class="stat-divider"></div>
        <div class="stat-item">
            <strong><?= $nextSchedule ? h(date('M j', strtotime($nextSchedule['collection_date']))) : '—' ?></strong>
            <span>Next collection</span>
        </div>
        <div class="stat-divider"></div>
        <div class="stat-item">
            <strong>Text alerts</strong>
            <span>Sent to every resident</span>
        </div>
    </div>
</section>

<div id="schedule"></div>
<?php if ($nextSchedule): ?>
    <section class="next-card">
        <div class="next-header">
            <strong>Next waste collection</strong>
            <span class="status-badge status-active">Active</span>
        </div>

        <div class="next-body">
            <div class="date-box">
                <small><?= h(date('D', strtotime($nextSchedule['collection_date']))) ?></small>
                <strong><?= h(date('d', strtotime($nextSchedule['collection_date']))) ?></strong>
                <small><?= h(date('M Y', strtotime($nextSchedule['collection_date']))) ?></small>
            </div>

            <div class="schedule-text">
                <h2><?= h(date('l, F j', strtotime($nextSchedule['collection_date']))) ?></h2>
                <p class="when"><?= h(fmtTime($nextSchedule['start_time'])) ?> to <?= h(fmtTime($nextSchedule['end_time'])) ?></p>
                <?= wasteChips($nextSchedule['waste_types']) ?>
                <p class="note"><?= h($nextSchedule['notes']) ?></p>
            </div>
        </div>
    </section>
<?php endif; ?>

<div class="sms-notice">
    <div>
        <strong>You also get a text when the schedule changes.</strong><br>
        No smartphone? A basic phone is enough.
    </div>
</div>

<section class="upcoming-section" id="upcoming">
    <div class="section-head">
        <h2>Upcoming collections</h2>

        <div class="view-toggle">
            <button type="button" class="toggle-btn active" data-view="list">List</button>
            <button type="button" class="toggle-btn" data-view="calendar">Calendar</button>
        </div>
    </div>

    <div id="list-view">
        <?php if ($upcoming): ?>
            <?php foreach ($upcoming as $row): ?>
                <article class="schedule-row">
                    <div class="date-pill">
                        <small><?= h(date('M', strtotime($row['collection_date']))) ?></small>
                        <strong><?= h(date('d', strtotime($row['collection_date']))) ?></strong>
                    </div>

                    <div class="info">
                        <strong><?= h(date('l, F j', strtotime($row['collection_date']))) ?></strong>
                        <span><?= h(fmtTime($row['start_time'])) ?> to <?= h(fmtTime($row['end_time'])) ?></span>
                        <?= wasteChips($row['waste_types']) ?>
                    </div>

                    <span class="status-badge status-active">Active</span>
                </article>
            <?php endforeach; ?>
        <?php else: ?>
            <div class="empty-message">No collections are scheduled yet. Check back soon.</div>
        <?php endif; ?>
    </div>

    <div id="calendar-view" class="hidden">
        <?php
        $monthTs = strtotime($selectedMonth . '-01');
        $prevMonth = date('Y-m', strtotime('-1 month', $monthTs));
        $nextMonth = date('Y-m', strtotime('+1 month', $monthTs));
        ?>

        <div class="calendar-nav">
            <a href="?m=<?= h($prevMonth) ?>" class="secondary-btn small">Previous</a>
            <strong><?= h(date('F Y', $monthTs)) ?></strong>
            <a href="?m=<?= h($nextMonth) ?>" class="secondary-btn small">Next</a>
        </div>

        <div class="calendar-grid">
            <?php foreach (['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'] as $day): ?>
                <div class="day-name"><?= h($day) ?></div>
            <?php endforeach; ?>

            <?php
            $firstDay = date('w', $monthTs);

            for ($i = 0; $i < $firstDay; $i++) {
                echo '<div class="calendar-cell empty"></div>';
            }

            $daysInMonth = date('t', $monthTs);

            for ($day = 1; $day <= $daysInMonth; $day++) {
                $dateKey = date('Y-m-d', strtotime($selectedMonth . '-' . sprintf('%02d', $day)));

                echo '<div class="calendar-cell' . ($dateKey === date('Y-m-d') ? ' today' : '') . '">';
                echo '<span class="day-number">' . $day . '</span>';

                if (!empty($calendarMap[$dateKey])) {
                    foreach ($calendarMap[$dateKey] as $item) {
                        echo '<span class="calendar-event" title="' . h(wasteTypeLabels($item['waste_types']) ?: 'General waste') . '">'
                            . h(fmtTime($item['start_time'], true))
                            . wasteDots($item['waste_types'])
                            . '</span>';
                    }
                }

                echo '</div>';
            }
            ?>
        </div>
    </div>
</section>

<section class="guide-section" id="guide">
    <div class="section-head">
        <div>
            <h2>Know your waste</h2>
            <p class="muted">Sort at home so collection goes faster. Each collection lists the bins the truck takes that day.</p>
        </div>
    </div>

    <figure class="scene">
        <img src="recycling-scene.jpg" alt="Six colour-coded bins for plastic, paper and cardboard, e-waste and metal, organic food waste, hazardous and mixed waste, and glass" loading="lazy">
    </figure>

    <div class="guide-grid">
        <?php foreach (wasteTypes() as $key => $type): ?>
            <div class="guide-item waste-<?= h($key) ?>">
                <svg class="bin" viewBox="0 0 48 62" aria-hidden="true">
                    <rect class="bin-lid" x="4" y="3" width="40" height="10" rx="3"/>
                    <path class="bin-body" d="M9 15h30l-3 38a3 3 0 0 1-3 2.8H15a3 3 0 0 1-3-2.8z"/>
                    <path class="bin-mark" d="M24 26l7 12H17z"/>
                    <circle class="bin-wheel" cx="15" cy="58.5" r="3.3"/>
                    <circle class="bin-wheel" cx="33" cy="58.5" r="3.3"/>
                </svg>
                <div>
                    <strong><?= h($type['label']) ?></strong>
                    <span><?= h($type['hint']) ?></span>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
</section>

<?php generatePageFooter(false); ?>
