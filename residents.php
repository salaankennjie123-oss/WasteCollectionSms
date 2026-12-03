<?php
require __DIR__ . '/config.php';
requireAdmin();

$page = 'residents';
$view = ($_GET['view'] ?? 'active') === 'archived' ? 'archived' : 'active';
$search = trim($_GET['q'] ?? '');

function ensureResidentNameColumns(): void
{
    try {
        $columns = query('SHOW COLUMNS FROM residents');
        $names = array_column($columns, 'Field');
        if (!in_array('first_name', $names, true)) query("ALTER TABLE residents ADD COLUMN first_name VARCHAR(50) NULL AFTER name");
        if (!in_array('middle_name', $names, true)) query("ALTER TABLE residents ADD COLUMN middle_name VARCHAR(50) NULL AFTER first_name");
        if (!in_array('last_name', $names, true)) query("ALTER TABLE residents ADD COLUMN last_name VARCHAR(50) NULL AFTER middle_name");

        $rows = query("SELECT resident_id,name,first_name,middle_name,last_name FROM residents");
        foreach ($rows as $row) {
            $first = trim((string)($row['first_name'] ?? ''));
            $middle = trim((string)($row['middle_name'] ?? ''));
            $last = trim((string)($row['last_name'] ?? ''));
            if ($first === '' || $last === '') {
                $parts = preg_split('/\s+/', trim((string)$row['name'])) ?: [];
                $first = $first ?: ($parts[0] ?? 'Resident');
                $last = $last ?: ($parts[count($parts)-1] ?? 'Unverified');
                if ($middle === '' && count($parts) >= 3) $middle = trim(implode(' ', array_slice($parts, 1, -1)));
                query("UPDATE residents SET first_name=?,middle_name=?,last_name=? WHERE resident_id=?", [$first,$middle,$last,(int)$row['resident_id']]);
            }
        }
    } catch (Throwable $e) {}
}

ensureResidentNameColumns();

function residentName(array $row): string
{
    $first = trim((string)($row['first_name'] ?? ''));
    $middle = trim((string)($row['middle_name'] ?? ''));
    $last = trim((string)($row['last_name'] ?? ''));
    if ($first !== '' || $last !== '') return trim($first . ' ' . ($middle !== '' ? $middle . ' ' : '') . $last);
    return trim((string)($row['name'] ?? ''));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'save_resident') {
        $residentId = (int)($_POST['resident_id'] ?? 0);
        $firstName = trim($_POST['first_name'] ?? '');
        $middleName = trim($_POST['middle_name'] ?? '');
        $lastName = trim($_POST['last_name'] ?? '');
        $mobile = trim($_POST['mobile_number'] ?? '');
        $sitio = trim($_POST['sitio'] ?? '');
        $mobileNormalized = normalizePhilippineMobile($mobile);
        $fullName = trim($firstName . ' ' . ($middleName !== '' ? $middleName . ' ' : '') . $lastName);

        if ($firstName === '' || $lastName === '') flash('First Name and Last Name are required.');
        elseif (!isValidPhilippineMobile($mobile)) flash('Mobile number must be in the format 09XX XXX XXXX.');
        elseif ($sitio === '') flash('Sitio is required.');
        else {
            $duplicate = fetchOne("SELECT resident_id FROM residents WHERE first_name=? AND middle_name=? AND last_name=? AND is_deleted=0 AND resident_id<>?", [$firstName,$middleName,$lastName,$residentId]);
            $mobileOwner = fetchOne("SELECT resident_id FROM residents WHERE mobile_number=? AND is_deleted=0 AND resident_id<>?", [$mobileNormalized,$residentId]);
            if ($duplicate) flash('This resident name already exists.');
            elseif ($mobileOwner) flash('This mobile number is already registered to another resident.');
            else {
                if ($residentId > 0) {
                    query("UPDATE residents SET name=?,first_name=?,middle_name=?,last_name=?,mobile_number=?,sitio=? WHERE resident_id=?", [$fullName,$firstName,$middleName,$lastName,$mobileNormalized,$sitio,$residentId]);
                    flash('Resident updated.');
                } else {
                    query("INSERT INTO residents (name,first_name,middle_name,last_name,mobile_number,sitio,is_deleted,deleted_at) VALUES (?,?,?,?,?,?,0,NULL)", [$fullName,$firstName,$middleName,$lastName,$mobileNormalized,$sitio]);
                    flash('Resident added.');
                }
            }
        }
        header('Location: residents.php?view=' . $view); exit;
    }

    if ($action === 'archive_resident') {
        $residentId=(int)($_POST['resident_id']??0);
        if($residentId>0){query("UPDATE residents SET is_deleted=1,deleted_at=NOW() WHERE resident_id=?",[$residentId]);flash('Resident moved to Recently Deleted.');}
        header('Location: residents.php?view=active'); exit;
    }

    if ($action === 'restore_resident') {
        $residentId=(int)($_POST['resident_id']??0);
        if($residentId>0){query("UPDATE residents SET is_deleted=0,deleted_at=NULL WHERE resident_id=?",[$residentId]);flash('Resident restored.');}
        header('Location: residents.php?view=archived'); exit;
    }
}

$archived = $view === 'archived';
$rows = query("SELECT * FROM residents WHERE is_deleted=? ORDER BY " . ($archived ? 'deleted_at DESC,name ASC' : 'last_name ASC,first_name ASC,name ASC'), [$archived ? 1 : 0]);

$activeCount=(int)(fetchOne("SELECT COUNT(*) total FROM residents WHERE is_deleted=0")['total']??0);
$archivedCount=(int)(fetchOne("SELECT COUNT(*) total FROM residents WHERE is_deleted=1")['total']??0);

generatePageHeader('Residents', true);
echo '<link rel="stylesheet" href="residents.css">';
?>
<section class="resident-page-head"><div><p class="eyebrow">Resident directory</p><h1><?= $archived ? 'Archived Residents' : 'Residents' ?></h1><p class="muted"><?= $archived ? 'Recently Deleted residents are kept here for restoration.' : 'Manage active residents and their contact information.' ?></p></div><?php if(!$archived):?><button type="button" class="primary-btn" data-open-modal="resident-modal" data-new-resident>＋ Add Resident</button><?php endif;?></section>
<div class="resident-tabs"><a class="<?= !$archived?'active':'' ?>" href="residents.php?view=active">Active <b><?= $activeCount ?></b></a><a class="<?= $archived?'active':'' ?>" href="residents.php?view=archived">Archived / Recently Deleted <b><?= $archivedCount ?></b></a></div>
<div class="resident-search"><span aria-hidden="true">⌕</span><input id="resident-live-search" type="search" value="<?= h($search) ?>" placeholder="Search by first, middle, or last name, mobile, or sitio" autocomplete="off"><button type="button" id="resident-clear-search" class="secondary-btn small">Clear</button></div>
<p id="resident-search-status" class="resident-search-status" aria-live="polite"></p>
<div class="panel resident-table-panel"><table class="data-table resident-data-table"><thead><tr><th>Name</th><th>Mobile</th><th>Sitio</th><th><?= $archived?'Archived':'Action' ?></th></tr></thead><tbody id="resident-table-body"><?php if($rows):foreach($rows as$row):?><tr class="resident-row" data-search="<?= h(strtolower(residentName($row).' '.$row['mobile_number'].' '.$row['sitio'].' '.($row['first_name']??'').' '.($row['middle_name']??'').' '.($row['last_name']??''))) ?>"><td><strong><?= h(residentName($row)) ?></strong><?php if($archived):?><small class="resident-legacy-name">Record ID <?= (int)$row['resident_id'] ?></small><?php endif;?></td><td><?= h(formatDisplayMobile($row['mobile_number'])) ?></td><td><?= h($row['sitio']) ?></td><td><?php if($archived):?><span class="archived-date"><?= h($row['deleted_at']?date('M j, Y g:i A',strtotime($row['deleted_at'])):'Archived') ?></span><form method="post" class="inline-form resident-action"><input type="hidden" name="csrf_token" value="<?= h(csrfToken()) ?>"><input type="hidden" name="action" value="restore_resident"><input type="hidden" name="resident_id" value="<?= (int)$row['resident_id'] ?>"><button class="secondary-btn small">Restore</button></form><?php else:?><button type="button" class="secondary-btn small" data-edit-resident='<?= h(json_encode($row,JSON_HEX_APOS|JSON_HEX_QUOT)) ?>'>Edit</button><form method="post" class="inline-form resident-action"><input type="hidden" name="csrf_token" value="<?= h(csrfToken()) ?>"><input type="hidden" name="action" value="archive_resident"><input type="hidden" name="resident_id" value="<?= (int)$row['resident_id'] ?>"><button type="submit" class="danger-btn small" onclick="return confirm('Move this resident to Archived / Recently Deleted?')">Archive</button></form><?php endif;?></td></tr><?php endforeach;else:?><tr class="resident-empty-row"><td colspan="4">No <?= $archived?'archived':'active' ?> residents found.</td></tr><?php endif;?></tbody></table><p id="resident-no-results" class="resident-no-results hidden">No residents match your search.</p></div>
<div id="resident-modal" class="modal hidden"><div class="modal-card resident-modal-card"><button type="button" class="resident-modal-close" data-close-modal="resident-modal" aria-label="Close">×</button><h2 id="resident-modal-title">Add Resident</h2><form method="post" id="resident-form"><input type="hidden" name="csrf_token" value="<?= h(csrfToken()) ?>"><input type="hidden" name="action" value="save_resident"><input type="hidden" name="resident_id" id="resident_id"><div class="resident-name-grid"><label>First Name *<input type="text" name="first_name" id="resident_first_name" required></label><label>Middle Name<input type="text" name="middle_name" id="resident_middle_name"></label><label>Last Name *<input type="text" name="last_name" id="resident_last_name" required></label></div><label>Mobile Number<input type="tel" name="mobile_number" id="resident_mobile" required placeholder="09XX XXX XXXX"></label><label>Sitio<input type="text" name="sitio" id="resident_sitio" required></label><div class="action-row"><button type="submit" class="primary-btn">Save Resident</button><button type="button" class="secondary-btn" data-close-modal="resident-modal">Cancel</button></div></form></div></div>
<?php generatePageFooter(true); ?>
