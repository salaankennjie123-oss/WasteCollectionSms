<?php
session_set_cookie_params(['lifetime'=>3600,'path'=>'/','domain'=>'','secure'=>!empty($_SERVER['HTTPS']),'httponly'=>true,'samesite'=>'Lax']);
session_start();
date_default_timezone_set('Asia/Manila');

define('DB_HOST','localhost'); define('DB_USER','root'); define('DB_PASS',''); define('DB_NAME','talusan_waste');
define('APP_NAME','Barangay Talusan');
define('LOGIN_MAX_ATTEMPTS',3); define('LOGIN_LOCK_SECONDS',300); define('SESSION_IDLE_TIMEOUT',1800);
define('SMS_PROVIDER','mock'); define('SMS_FAIL_RATE',0.05); define('SMS_HTTP_URL',''); define('SMS_HTTP_API_KEY',''); define('SMS_HTTP_SENDER','TALUSAN');
mysqli_report(MYSQLI_REPORT_OFF);

function db(): mysqli {
    static $conn=null;
    if($conn===null){$conn=new mysqli(DB_HOST,DB_USER,DB_PASS,DB_NAME);if($conn->connect_errno)throw new RuntimeException('Database connection failed: '.$conn->connect_error);$conn->set_charset('utf8mb4');}
    return $conn;
}
function query(string $sql,array $params=[],bool $returnInsertId=false) {
    $stmt=db()->prepare($sql);if(!$stmt)throw new RuntimeException('SQL prepare failed: '.db()->error);
    if($params){$types='';foreach($params as$value){if(is_int($value)||is_bool($value))$types.='i';elseif(is_float($value))$types.='d';else$types.='s';}$stmt->bind_param($types,...$params);}
    $stmt->execute();$result=$stmt->get_result();if($result)return$result->fetch_all(MYSQLI_ASSOC);if($returnInsertId)return db()->insert_id;return true;
}
function fetchOne(string $sql,array $params=[]){$rows=query($sql,$params);return$rows[0]??null;}
function h($value):string{return htmlspecialchars((string)$value,ENT_QUOTES,'UTF-8');}
function flash(string $message):void{$_SESSION['flash']=$message;}
function csrfToken():string{if(empty($_SESSION['csrf_token']))$_SESSION['csrf_token']=bin2hex(random_bytes(32));return$_SESSION['csrf_token'];}
function verifyCsrf():void{if($_SERVER['REQUEST_METHOD']!=='POST')return;if(!isset($_POST['csrf_token'])){http_response_code(419);die('CSRF token missing.');}if(!hash_equals($_SESSION['csrf_token']??'',(string)$_POST['csrf_token'])){http_response_code(419);die('Invalid CSRF token.');}}
function endSession():void{$_SESSION=[];if(ini_get('session.use_cookies')){$p=session_get_cookie_params();setcookie(session_name(),'',time()-42000,$p['path'],$p['domain'],$p['secure'],$p['httponly']);}if(session_status()===PHP_SESSION_ACTIVE)session_destroy();}
function requireAdmin():void{if(empty($_SESSION['admin'])||empty($_SESSION['admin']['admin_id'])){header('Location: login.php');exit;} $last=(int)($_SESSION['last_activity']??time());if(time()-$last>SESSION_IDLE_TIMEOUT){endSession();session_start();flash('You were signed out after being inactive. Please sign in again.');header('Location: login.php');exit;}$_SESSION['last_activity']=time();}
function ensureLoginThrottleTable():void{query("CREATE TABLE IF NOT EXISTS login_throttle (username VARCHAR(50) NOT NULL PRIMARY KEY,failed_attempts INT NOT NULL DEFAULT 0,locked_until INT UNSIGNED NOT NULL DEFAULT 0,last_ip VARCHAR(45) NULL,updated_at INT UNSIGNED NOT NULL DEFAULT 0) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");}
function loginKey(string $username):string{return mb_substr(mb_strtolower(trim($username)),0,50);}
function loginLockRemaining(string$key):int{$row=fetchOne('SELECT locked_until FROM login_throttle WHERE username=?',[$key]);if(!$row)return 0;$until=(int)$row['locked_until'];$left=$until-time();if($left>0)return$left;if($until>0)query('UPDATE login_throttle SET failed_attempts=0,locked_until=0 WHERE username=?',[$key]);return 0;}
function loginRegisterFailure(string$key):array{$ip=substr((string)($_SERVER['REMOTE_ADDR']??''),0,45);$now=time();query("INSERT INTO login_throttle (username,failed_attempts,locked_until,last_ip,updated_at) VALUES (?,1,0,?,?) ON DUPLICATE KEY UPDATE failed_attempts=failed_attempts+1,last_ip=?,updated_at=?",[$key,$ip,$now,$ip,$now]);$row=fetchOne('SELECT failed_attempts FROM login_throttle WHERE username=?',[$key]);$count=(int)($row['failed_attempts']??1);if($count>=LOGIN_MAX_ATTEMPTS){query('UPDATE login_throttle SET locked_until=? WHERE username=?',[$now+LOGIN_LOCK_SECONDS,$key]);return['left'=>0,'lock'=>LOGIN_LOCK_SECONDS];}return['left'=>LOGIN_MAX_ATTEMPTS-$count,'lock'=>0];}
function loginClearFailures(string$key):void{query('DELETE FROM login_throttle WHERE username=?',[$key]);}
function formatLockTime(int$seconds):string{$m=intdiv($seconds,60);$s=$seconds%60;return$m>0?"{$m} min {$s} sec":"{$s} sec";}
function currentAdmin():?array{return$_SESSION['admin']??null;}

function normalizePhilippineMobile($value):string{$digits=preg_replace('/\D+/','',(string)$value);if(preg_match('/^0?9\d{9}$/',$digits)){return'+63'.ltrim($digits,'0');}return'';}
function formatDisplayMobile($value):string{$digits=preg_replace('/\D+/','',(string)$value);if(preg_match('/^63\d{10}$/',$digits))return'+63 '.substr($digits,2,3).' '.substr($digits,5,3).' '.substr($digits,8,4);if(preg_match('/^09\d{9}$/',$digits))return'09'.substr($digits,2,3).' '.substr($digits,5,3).' '.substr($digits,8,4);return(string)$value;}
/** Display-only masking. The full number remains in the database for editing and SMS delivery. */
function formatMaskedMobile($value):string{$digits=preg_replace('/\D+/','',(string)$value);if(preg_match('/^63(\d{10})$/',$digits,$m)){return'09** *** '.substr($m[1],7,3);}if(preg_match('/^09(\d{9})$/',$digits,$m)){return'09** *** '.substr($m[1],6,3);}if(strlen($digits)>=7)return substr($digits,0,1).'***'.substr($digits,-3);return'***';}
function formatPhilippineMobileInput($value):string{$digits=preg_replace('/\D+/','',(string)$value);if(strlen($digits)<=4)return$digits;if(strlen($digits)<=7)return substr($digits,0,4).' '.substr($digits,4);if(strlen($digits)<=11)return substr($digits,0,4).' '.substr($digits,4,3).' '.substr($digits,7,4);return substr($digits,0,4).' '.substr($digits,4,3).' '.substr($digits,7,4);}
function isValidPhilippineMobile($value):bool{$digits=preg_replace('/\D+/','',(string)$value);return preg_match('/^09\d{9}$/',$digits)===1;}
function residentNameExists($name,$excludeId=0):bool{$name=trim((string)$name);if($name==='')return false;$sql='SELECT resident_id FROM residents WHERE LOWER(name)=? AND is_deleted=0';$params=[strtolower($name)];if($excludeId>0){$sql.=' AND resident_id<>?';$params[]=$excludeId;}return fetchOne($sql,$params)!==null;}
function logScheduleAction(int$scheduleId,string$action,string$details=''):void{$admin=currentAdmin();$adminId=$admin['admin_id']??1;query('INSERT INTO schedule_logs (schedule_id,admin_id,action,details) VALUES (?,?,?,?)',[$scheduleId,$adminId,$action,$details]);}

function wasteTypes():array{return['plastic'=>['label'=>'Plastic','hint'=>'Bottles, sachets, bags, containers'],'paper'=>['label'=>'Paper & cardboard','hint'=>'Newspaper, boxes, clean paper'],'ewaste'=>['label'=>'E-waste & metal','hint'=>'Phones, cables, keyboards, cans, scrap metal'],'organic'=>['label'=>'Organic / food waste','hint'=>'Food scraps, leaves, garden trimmings'],'hazardous'=>['label'=>'Hazardous / mixed','hint'=>'Batteries, bulbs, expired medicine, mixed waste'],'glass'=>['label'=>'Glass','hint'=>'Bottles, jars, mirrors, broken glass']];}
function parseWasteTypes($value):array{$list=is_array($value)?$value:explode(',',(string)$value);$list=array_map(static fn($v)=>strtolower(trim((string)$v)), $list);$legacy=['biodegradable'=>['organic'],'glassmetal'=>['glass','ewaste'],'residual'=>['hazardous']];foreach($list as$key){foreach($legacy[$key]??[]as$mapped)$list[]=$mapped;}return array_values(array_intersect(array_keys(wasteTypes()),$list));}
function wasteTypeLabels($value):string{$types=wasteTypes();return implode(', ',array_map(static fn($key)=>$types[$key]['label'],parseWasteTypes($value)));}
function wasteChips($value):string{$types=wasteTypes();$keys=parseWasteTypes($value);if(!$keys)return'<span class="waste-chips"><span class="waste-chip waste-general">General waste</span></span>'; $html='';foreach($keys as$key)$html.='<span class="waste-chip waste-'.$key.'">'.h($types[$key]['label']).'</span>';return'<span class="waste-chips">'.$html.'</span>';}
function wasteDots($value):string{$types=wasteTypes();$html='';foreach(parseWasteTypes($value)as$key)$html.='<i class="dot waste-'.$key.'" title="'.h($types[$key]['label']).'"></i>';return$html!==''?'<span class="waste-dots">'.$html.'</span>':'';}
function fmtTime($time,bool$short=false):string{$ts=strtotime((string)$time);if($ts===false)return(string)$time;return$short?date('g:ia',$ts):date('g:i A',$ts);}
function getNextSchedule():?array{$rows=query("SELECT * FROM schedules WHERE status='Active' AND collection_date>=CURDATE() ORDER BY collection_date ASC,start_time ASC LIMIT 1");return$rows[0]??null;}
function getUpcomingSchedules():array{return query("SELECT * FROM schedules WHERE status='Active' AND collection_date>=CURDATE() ORDER BY collection_date ASC,start_time ASC LIMIT 10");}
function getFailedSmsCount():int{$row=fetchOne("SELECT COUNT(*) AS total FROM sms_logs WHERE status='failed'");return(int)($row['total']??0);}
function getResidentCount():int{$row=fetchOne("SELECT COUNT(*) AS total FROM residents WHERE is_deleted=0");return(int)($row['total']??0);}
function getActiveScheduleCount():int{$row=fetchOne("SELECT COUNT(*) AS total FROM schedules WHERE status='Active' AND collection_date>=CURDATE()");return(int)($row['total']??0);}
function getAdminByUsername(string$username):?array{return fetchOne('SELECT * FROM admin WHERE username=?',[$username]);}

function generatePageHeader(string$title,bool$isAdmin=false,string$bodyClass=''){
global$page;$flash=$_SESSION['flash']??null;unset($_SESSION['flash']);$classes=trim(($isAdmin?'admin-page':'public-page').' '.$bodyClass);
echo'<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>'.h($title).'</title><link rel="icon" type="image/png" href="logo.png"><link rel="stylesheet" href="style.css"></head><body class="'.h($classes).'">';
if($isAdmin){$admin=currentAdmin();$initials='';$nameParts=preg_split('/\s+/',trim($admin['full_name']??'Admin'));foreach(array_slice($nameParts,0,2)as$part)$initials.=strtoupper(substr($part,0,1));echo'<div class="admin-shell"><aside class="sidebar"><div class="brand-wrap"><img src="logo.png" alt="Barangay Talusan seal" class="brand-logo"><div class="brand-text"><strong>Barangay Talusan</strong><small>Waste Collection</small></div></div><nav class="sidebar-nav"><a href="performance.php" class="'.($page==='dashboard'?'active':'').'">Dashboard</a><a href="schedule-manager.php" class="'.($page==='schedules'?'active':'').'">Manage Schedule</a><a href="admin.php?p=schedule_logs" class="'.($page==='schedule_logs'?'active':'').'">Schedule Logs</a><a href="admin.php?p=sms" class="'.($page==='sms'?'active':'').'">SMS Delivery Log</a><a href="residents.php" class="'.($page==='residents'?'active':'').'">Residents</a><a href="residents.php?view=archived" class="'.($page==='deleted_residents'?'active':'').'">Archived Residents</a></nav><form method="post" action="logout.php" class="logout-form"><input type="hidden" name="csrf_token" value="'.h(csrfToken()).'"><button type="submit" class="logout-btn">Log out</button></form></aside><div class="admin-main"><header class="admin-topbar"><div class="topbar-user"><span class="avatar">'.h($initials).'</span><div><strong>'.h($admin['full_name']??'Admin').'</strong><small>'.h($admin['position']??'Barangay Secretary').'</small></div></div></header><main class="admin-content">';}
else{echo'<header class="public-header"><div class="public-nav"><a href="index.php" class="brand-inline"><img src="logo.png" alt="Barangay Talusan seal"><span>Barangay Talusan</span></a><nav class="public-links"><a href="index.php#schedule">Schedule</a><a href="index.php#upcoming">Upcoming</a><a href="index.php#guide">Waste guide</a><a href="feedback.php">Feedback</a>';if(!empty($_SESSION['admin']['admin_id']))echo'<a href="performance.php" class="nav-cta">Dashboard</a>';else echo'<a href="login.php" class="nav-cta">Admin Login</a>';echo'</nav></div></header><main class="public-content">';}
if($flash)echo'<div class="flash-message">'.h($flash).'</div>';}
function generatePageFooter(bool$isAdmin=false){echo'</main>';if($isAdmin)echo'</div></div>';echo'<footer class="site-footer"><div class="footer-inner"><div class="brand-inline footer-brand"><img src="logo.png" alt="Barangay Talusan seal"><span>Barangay Talusan – Waste Collection</span></div><div class="barangay-hall">Barangay Hall</div></div></footer><script src="app.js"></script></body></html>';}
require_once __DIR__.'/sms.php';
