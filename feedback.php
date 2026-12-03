<?php
require __DIR__ . '/config.php';

$error = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();

    $scheduleId = (int) ($_POST['schedule_id'] ?? 0);
    $residentId = (int) ($_POST['resident_id'] ?? 0);
    $sitio = trim($_POST['sitio'] ?? '');
    $rating = (int) ($_POST['rating'] ?? 0);
    $category = trim($_POST['concern_category'] ?? '');
    $comments = trim($_POST['comments'] ?? '');

    $schedule = fetchOne(
        "SELECT schedule_id FROM schedules WHERE schedule_id=? AND collection_date<=CURDATE() AND operational_status IN ('Completed','Postponed','Missed')",
        [$scheduleId]
    );

    if (!$schedule) {
        $error = 'Select a collection that has a recorded outcome.';
    } elseif ($rating < 1 || $rating > 5) {
        $error = 'Choose an overall satisfaction rating.';
    } elseif ($sitio === '') {
        $error = 'Enter your sitio or area.';
    } else {
        $satisfaction = $rating >= 4 ? 'Positive' : ($rating === 3 ? 'Neutral' : 'Negative');
        query(
            "INSERT INTO collection_feedback (schedule_id, resident_id, sitio, rating, satisfaction, concern_category, comments) VALUES (?, ?, ?, ?, ?, ?, ?)",
            [$scheduleId, $residentId > 0 ? $residentId : null, $sitio, $rating, $satisfaction, $category, $comments]
        );
        $success = 'Thank you. Your feedback was recorded for this collection.';
    }
}

$schedules = query("SELECT schedule_id,collection_date,coverage_area FROM schedules WHERE collection_date<=CURDATE() AND operational_status IN ('Completed','Postponed','Missed') ORDER BY collection_date DESC LIMIT 30");
$residents = query("SELECT resident_id,name,sitio FROM residents WHERE is_deleted=0 ORDER BY name");

generatePageHeader('Collection Feedback', false);
?>
<section class="feedback-page">
  <div class="section-head"><div>
    <p class="eyebrow">Resident feedback</p>
    <h1>Share your collection experience</h1>
    <p class="muted">Your feedback helps Barangay Talusan improve waste collection services.</p>
  </div></div>
  <?php if ($success): ?><div class="success-box"><?= h($success) ?></div><?php endif; ?>
  <?php if ($error): ?><div class="alert-box"><?= h($error) ?></div><?php endif; ?>
  <form method="post" class="panel feedback-form">
    <input type="hidden" name="csrf_token" value="<?= h(csrfToken()) ?>">
    <label>Collection
      <select name="schedule_id" required>
        <option value="">Select a recorded collection</option>
        <?php foreach ($schedules as $schedule): ?>
          <option value="<?= (int)$schedule['schedule_id'] ?>"><?= h(date('F j, Y', strtotime($schedule['collection_date'])) . ' — ' . ($schedule['coverage_area'] ?: 'Barangay-wide')) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label>Resident name (optional)
      <select name="resident_id"><option value="0">Prefer not to identify</option>
        <?php foreach ($residents as $resident): ?><option value="<?= (int)$resident['resident_id'] ?>"><?= h($resident['name'] . ' — ' . $resident['sitio']) ?></option><?php endforeach; ?>
      </select>
    </label>
    <label>Sitio or area<input type="text" name="sitio" required></label>
    <fieldset class="rating-field"><legend>Overall satisfaction</legend><div class="rating-options">
      <?php for ($rating=1; $rating<=5; $rating++): ?><label><input type="radio" name="rating" value="<?= $rating ?>" required><span><?= $rating ?> ★</span></label><?php endfor; ?>
    </div></fieldset>
    <label>Collection concern<select name="concern_category"><option value="">No specific concern</option><option>Collection Timeliness</option><option>Collection Service Quality</option><option>Waste Collection Completeness</option><option>General Satisfaction</option><option>Other Concerns</option></select></label>
    <label>Additional comments<textarea name="comments" rows="5" placeholder="Describe the issue or service experience"></textarea></label>
    <button type="submit" class="primary-btn">Submit feedback</button>
  </form>
</section>
<?php generatePageFooter(false); ?>
