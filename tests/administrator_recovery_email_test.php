<?php
declare(strict_types=1);

// Isolated schema-017 fixtures and encrypted queue; never connects to MariaDB or SMTP.
define('APP_ROOT', dirname(__DIR__));
define('APP_BASE_URL', '');
date_default_timezone_set('UTC');
final class RecoveryFixturePDO extends PDO
{
    public function __construct()
    {
        parent::__construct('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
        $this->sqliteCreateFunction('NOW', static fn(...$args) => $args ? (new DateTimeImmutable())->format('Y-m-d H:i:s.u') : gmdate('Y-m-d H:i:s'));
        $this->sqliteCreateFunction('UNIX_TIMESTAMP', static fn($value) => $value === null ? null : (float)(new DateTimeImmutable($value))->format('U.u'));
        $this->exec('PRAGMA foreign_keys=ON');
    }
    private function sql(string $sql): string
    {
        if (str_contains($sql, 'information_schema.COLUMNS')) { return 'SELECT 8'; }
        $sql = str_replace([' FOR UPDATE', 'INSERT IGNORE', ' ORDER BY updated_at LIMIT 500'], ['', 'INSERT OR IGNORE', ''], $sql);
        return preg_replace_callback('/DATE_(ADD|SUB)\(NOW\(\), INTERVAL (\d+) (MINUTE|SECOND)\)/',
            static fn($m) => "datetime('now','".($m[1] === 'ADD' ? '+' : '-').$m[2].' '.strtolower($m[3])."s')", $sql);
    }
    public function query(string $query, ?int $fetchMode = null, mixed ...$args): PDOStatement|false
    { return $fetchMode === null ? parent::query($this->sql($query)) : parent::query($this->sql($query), $fetchMode, ...$args); }
    public function prepare(string $query, array $options = []): PDOStatement|false { return parent::prepare($this->sql($query), $options); }
}
$pdo = new RecoveryFixturePDO();
function get_db_connection(): PDO { return $GLOBALS['pdo']; }
function e(string $value): string { return htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); }
function app_url(string $path): string { return '/'.$path; }
function validate_csrf_token(string $token): void { if ($token !== 'fixture-csrf') { throw new InvalidArgumentException('Invalid token'); } }
function redirect(string $path): never { throw new RuntimeException('Unexpected redirect'); }
final class SmtpEmailService
{
    public static array $messages = [];
    public static bool $fail = false;
    public function sendText(string $recipient, string $subject, string $body): void
    {
        if (self::$fail) { throw new RuntimeException('Synthetic SMTP failure'); }
        self::$messages[] = compact('recipient', 'subject', 'body');
    }
}
class StoreInformationService { public function recoveryEmail(): string { throw new RuntimeException('Store Information must not supply recovery recipients'); } }
class AdminProfileService {}
require APP_ROOT.'/app/Services/PasswordRecoveryQueue.php';
require APP_ROOT.'/app/Services/PasswordRecoveryService.php';
require APP_ROOT.'/app/Services/PasswordRecoveryQueueWorker.php';
require APP_ROOT.'/app/Services/AdminSettingsService.php';
require APP_ROOT.'/app/Services/SessionSecurity.php';
$pdo->exec('CREATE TABLE roles(id INTEGER PRIMARY KEY,name TEXT,slug TEXT,permissions TEXT,scope TEXT,is_system INTEGER)');
$pdo->exec('CREATE TABLE users(id INTEGER PRIMARY KEY,full_name TEXT,username TEXT UNIQUE,password_hash TEXT,role TEXT,role_id INTEGER REFERENCES roles(id),is_active INTEGER DEFAULT 1,deleted_at TEXT,auth_version INTEGER DEFAULT 1,recovery_invalidated_at TEXT,recovery_email TEXT UNIQUE,recovery_email_verified_at TEXT,last_login_at TEXT,created_at TEXT DEFAULT CURRENT_TIMESTAMP,updated_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$pdo->exec('CREATE TABLE password_reset_otps(id INTEGER PRIMARY KEY AUTOINCREMENT,user_id INTEGER REFERENCES users(id),purpose TEXT,otp_hmac TEXT,expires_at TEXT,incorrect_attempts INTEGER DEFAULT 0,is_consumed INTEGER DEFAULT 0,created_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$pdo->exec('CREATE TABLE password_reset_rate_limits(operation TEXT,scope TEXT,key_hmac TEXT,window_started_at TEXT,attempt_count INTEGER,blocked_until TEXT,updated_at TEXT DEFAULT CURRENT_TIMESTAMP,PRIMARY KEY(operation,scope,key_hmac))');
$pdo->exec('CREATE TABLE history(id INTEGER PRIMARY KEY,user_id INTEGER REFERENCES users(id),amount INTEGER)');
$q=$pdo->prepare('INSERT INTO roles VALUES(?,?,?,?,?,?)');
$q->execute([1,'Admin','admin',json_encode(array_keys(UserAccess::PERMISSIONS)),'all',1]);
$q->execute([2,'Cashier','cashier','["dashboard","pos"]','own',1]);
$q->execute([3,'Manager','manager','["dashboard","user_management"]','all',0]);
$password=bin2hex(random_bytes(16));$hash=password_hash($password,PASSWORD_DEFAULT);
$q=$pdo->prepare('INSERT INTO users(id,full_name,username,password_hash,role,role_id) VALUES(?,?,?,?,?,?)');
foreach ([[1,'Administrator','admin.fixture','admin',1],[2,'Cashier','cashier.fixture','cashier',2],[3,'Manager','manager.fixture','admin',3]] as $u) { $q->execute([$u[0],$u[1],$u[2],$hash,$u[3],$u[4]]); }
$pdo->exec('INSERT INTO history VALUES(1,2,12345)');
$directory=sys_get_temp_dir().'/gabols-admin-email-test-'.bin2hex(random_bytes(8));
mkdir($directory,0700);mkdir($directory.'/queue',0700);
putenv('PASSWORD_RESET_QUEUE_PATH='.$directory.'/queue');putenv('PASSWORD_RESET_QUEUE_KEY='.bin2hex(random_bytes(32)));
putenv('PASSWORD_RESET_HMAC_KEY='.bin2hex(random_bytes(32)));putenv('APP_ADMIN_CONFIRM_THROTTLE_DIR='.$directory.'/confirm');
$_SERVER['REMOTE_ADDR']='127.0.0.1';$_SERVER['DOCUMENT_ROOT']=APP_ROOT.'/public';
$queue=new PasswordRecoveryQueue();$service=new PasswordRecoveryService();$worker=new PasswordRecoveryQueueWorker($queue,$service);
$checks=0;
function check(bool $value,string $label): void { if(!$value){throw new RuntimeException('FAIL: '.$label);} $GLOBALS['checks']++; }
function rejects(callable $action,string $message): void
{ try{$action();}catch(InvalidArgumentException $e){check(str_contains($e->getMessage(),$message),$message);return;} throw new RuntimeException('FAIL: expected rejection '.$message); }
function limits(): void { get_db_connection()->exec('DELETE FROM password_reset_rate_limits'); }
function renderEmailModal(int $id,int $actorId=1,array $override=[]): DOMXPath
{
    $actor=UserAccess::account($actorId);$users=AdminSettingsService::users($actorId);$roles=AdminSettingsService::roles($actorId);
    $editingUser=AdminSettingsService::user($actorId,$id);$values=array_replace($editingUser,$override);$rolesAvailable=true;$error='';$errorForm='';$csrfToken='fixture-csrf';$createValues=[];
    $recoveryAdministrator=AdminSettingsService::recoveryEmailAdministrator($actorId);
    ob_start();require APP_ROOT.'/app/Views/admin/settings/users.php';$html=ob_get_clean();$doc=new DOMDocument();libxml_use_internal_errors(true);$doc->loadHTML($html);libxml_clear_errors();return new DOMXPath($doc);
}
function removeFixture(string $path): void
{
    $root=strtolower(str_replace('\\','/',(string)realpath($GLOBALS['directory']))).'/';
    $target=strtolower(str_replace('\\','/',(string)realpath($path))).'/';
    if($root==='/'||!str_starts_with($target,$root)){throw new RuntimeException('Fixture cleanup escaped its directory');}
    foreach(scandir($path)?:[] as $name){if($name==='.'||$name==='..'){continue;}$file=$path.'/'.$name;if(is_dir($file)){removeFixture($file);}else{unlink($file);}}rmdir($path);
}


function saveProfile(int $id,array $extra=[]): array
{
    $u=UserAccess::account($id);
    return array_replace(['full_name'=>$u['full_name'],'username'=>$u['username'],'role_id'=>(string)$u['role_id'],'is_active'=>(string)$u['is_active']],$extra);
}
function saveEmail(string $email,int $actorId=1,int $targetId=1): array
{ return AdminSettingsService::saveUser($actorId,$targetId,saveProfile($targetId,['recovery_email'=>$email])); }
function flash_message(string $type,string $message): void {}

$probe=$argv[1]??'';
if(in_array($probe,['--csrf','--get','--denied','--save'],true)){
    require APP_ROOT.'/app/Middleware/AuthMiddleware.php';require APP_ROOT.'/app/Middleware/RoleMiddleware.php';require APP_ROOT.'/app/Controllers/AdminSettingsController.php';
    $id=$probe==='--denied'?2:1;$user=UserAccess::account($id);
    $_SESSION=['user_id'=>$id,'auth_version'=>(string)$user['auth_version'],'authenticated_at'=>time(),'last_authenticated_activity'=>time()];
    $_SERVER['REQUEST_URI']='/admin/settings/users/save';$_SERVER['REQUEST_METHOD']=$probe==='--get'?'GET':'POST';$_SERVER['HTTP_ACCEPT']='application/json';
    $_POST=saveProfile(1,['user_id'=>'1','csrf_token'=>$probe==='--save'?'fixture-csrf':'invalid','recovery_email'=>'saved@example.invalid']);
    register_shutdown_function(static function()use($directory):void{echo 'HTTP ',http_response_code(),'; otps=',get_db_connection()->query('SELECT COUNT(*) FROM password_reset_otps')->fetchColumn(),'; email_saved=',(int)(UserAccess::account(1)['recovery_email']==='saved@example.invalid'),PHP_EOL;removeFixture($directory);});
    (new AdminSettingsController())->saveUser();exit;
}

try{
    check(UserAccess::protectedAdministrator()['id']===1,'Original protected Administrator selected');
    $profileBefore=$pdo->query('SELECT id,username,password_hash,role_id,is_active,auth_version FROM users ORDER BY id')->fetchAll();
    check(AdminSettingsService::recoveryEmailAdministrator(1)!==null,'Protected Administrator may view own email');
    check(AdminSettingsService::recoveryEmailAdministrator(3)===null,'Other managers cannot view recovery email');
    check(!array_key_exists('recovery_email',AdminSettingsService::user(3,1)),'Public user data does not disclose recovery email');
    rejects(fn()=>saveEmail('other@example.invalid',3),'Only the protected');
    rejects(fn()=>saveEmail('other@example.invalid',1,2),'Only the protected');
    rejects(fn()=>saveEmail('other@example.invalid',3,3),'Only the protected');
    rejects(fn()=>saveEmail('other@example.invalid',2,2),'User Management');
    foreach(['','not-an-email',"bad\r\n@example.invalid",str_repeat('a',255).'@example.invalid'] as $invalid){rejects(fn()=>saveEmail($invalid),'valid recovery email');}
    rejects(fn()=>AdminSettingsService::saveUser(1,1,saveProfile(1,['recovery_email'=>['invalid']])),'form value is invalid');
    $create=['full_name'=>'New user','username'=>'new.fixture','role_id'=>'2','is_active'=>'1','password'=>$password,'password_confirmation'=>$password,'recovery_email'=>'other@example.invalid'];
    rejects(fn()=>AdminSettingsService::saveUser(1,0,$create),'Only the protected');
    check((int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn()===3,'Email cannot be assigned through Add User');
    $pdo->exec("UPDATE users SET recovery_email='reserved@example.invalid' WHERE id=2");
    rejects(fn()=>saveEmail('reserved@example.invalid'),'already assigned');
    check($profileBefore===$pdo->query('SELECT id,username,password_hash,role_id,is_active,auth_version FROM users ORDER BY id')->fetchAll(),'Rejected updates are atomic');
    $queue->enqueueRecoveryRequest('cashier.fixture');$worker->run();check(SmtpEmailService::$messages===[],'No Store Information fallback when Administrator email is missing');
    $q=$pdo->prepare('INSERT INTO password_reset_otps(user_id,purpose,otp_hmac,expires_at) VALUES(?,?,?,datetime(\'now\',\'+5 minutes\'))');
    foreach(['password_reset','email_verification'] as $purpose){$q->execute([2,$purpose,bin2hex(random_bytes(32))]);}
    $queue->enqueueRecoveryRequest('manager.fixture');
    $saved=saveEmail(' First@Example.Invalid ');
    check($saved['actor_reauth']===false,'Email-only save preserves authenticated session');
    check(UserAccess::account(1)['recovery_email']==='first@example.invalid','Save changes normalizes and persists email without extra credentials');
    check(UserAccess::account(1)['recovery_email_verified_at']===null,'Direct save does not falsely mark mailbox verified');
    check((int)$pdo->query('SELECT COUNT(*) FROM password_reset_otps WHERE is_consumed=0')->fetchColumn()===0,'Email change consumes outstanding codes');
    check((int)$pdo->query('SELECT COUNT(*) FROM users WHERE recovery_invalidated_at IS NOT NULL')->fetchColumn()===3,'Email change invalidates every account queued request');
    check(!glob($directory.'/queue/pending/*.job'),'Old pending requests cannot suppress fresh requests');
    $queue->enqueueRecoveryRequest('cashier.fixture');$worker->run();$message=end(SmtpEmailService::$messages);
    check($message['recipient']==='first@example.invalid'&&$message['subject']==='Password recovery code','Forgot Password uses saved Administrator email without verification requirement');
    preg_match('/\b([0-9]{6})\b/',$message['body'],$match);$code=$match[1];
    $grant=$service->verifyCode('cashier.fixture',$code,'127.0.0.1');check(is_array($grant),'Existing OTP validation still works');
    $otpBefore=$pdo->query('SELECT * FROM password_reset_otps ORDER BY id DESC LIMIT 1')->fetch();
    check(strlen($otpBefore['otp_hmac'])===64&&$otpBefore['otp_hmac']!==$code,'Only password recovery HMAC stored');
    $queue->enqueueRecoveryRequest('manager.fixture');
    $cutoffBefore=$pdo->query('SELECT recovery_invalidated_at FROM users ORDER BY id')->fetchAll();
    saveEmail('first@example.invalid');
    check($otpBefore===$pdo->query('SELECT * FROM password_reset_otps ORDER BY id DESC LIMIT 1')->fetch(),'Unchanged email preserves outstanding OTP');
    check($cutoffBefore===$pdo->query('SELECT recovery_invalidated_at FROM users ORDER BY id')->fetchAll(),'Unchanged save does not invalidate recovery');
    check(count(glob($directory.'/queue/pending/*.job'))===1,'Unchanged save preserves pending requests');
    saveEmail('replacement@example.invalid');
    check((int)$pdo->query('SELECT COUNT(*) FROM password_reset_otps WHERE is_consumed=0')->fetchColumn()===0,'Replacement invalidates all prior OTPs');
    check(!glob($directory.'/queue/pending/*.job')&&!glob($directory.'/queue/active/*.job'),'Replacement invalidates queued and active jobs');
    $newPassword=bin2hex(random_bytes(12));rejects(fn()=>$service->resetPassword($grant,$newPassword,$newPassword,'127.0.0.1'),'expired');limits();
    $queue->enqueueRecoveryRequest('manager.fixture');$worker->run();$message=end(SmtpEmailService::$messages);
    check($message['recipient']==='replacement@example.invalid','All accounts dynamically use replacement address');
    // Old email-verification jobs are harmless after their endpoint is removed.
    $queue->enqueueRecoveryRequest('legacy.email.challenge');$path=glob($directory.'/queue/pending/*.job')[0];$id=explode('.',basename($path))[0];
    $decrypt=new ReflectionMethod(PasswordRecoveryQueue::class,'decryptFile');$encrypt=new ReflectionMethod(PasswordRecoveryQueue::class,'encrypt');
    $job=$decrypt->invoke($queue,$path,$id);$job['purpose']='email_verification';file_put_contents($path,$encrypt->invoke($queue,$job,$id));
    $sent=count(SmtpEmailService::$messages);$worker->run();check(count(SmtpEmailService::$messages)===$sent,'Obsolete email verification jobs are discarded');
    $queue->enqueueRecoveryRequest('cashier.fixture');$path=glob($directory.'/queue/pending/*.job')[0];$id=explode('.',basename($path))[0];$job=$decrypt->invoke($queue,$path,$id);$job['queued_at']=time()-301;file_put_contents($path,$encrypt->invoke($queue,$job,$id));
    $worker->run();check(count(SmtpEmailService::$messages)===$sent&&!glob($directory.'/queue/pending/*.job'),'Expired password requests remain safely discarded');
    SmtpEmailService::$fail=true;$queue->enqueueRecoveryRequest('cashier.fixture');$worker->run();
    $pending=glob($directory.'/queue/pending/*.job');check(count($pending)===1,'SMTP failure retains bounded worker retries');
    $retryOtp=$pdo->query("SELECT id,otp_hmac,expires_at FROM password_reset_otps WHERE user_id=2 AND purpose='password_reset' ORDER BY id DESC LIMIT 1")->fetch();
    SmtpEmailService::$fail=false;$parts=explode('.',basename($pending[0]));rename($pending[0],$directory.'/queue/pending/'.$parts[0].'.'.$parts[1].'.'.(time()-1).'.job');$worker->run();
    check($retryOtp===$pdo->query('SELECT id,otp_hmac,expires_at FROM password_reset_otps WHERE id='.$retryOtp['id'])->fetch(),'SMTP retry preserves OTP and expiry');
    $xp=renderEmailModal(1);
    check($xp->query('//dialog[@id="add-user-dialog"]//input[@type="email"]')->length===0,'Add User has no email field');
    check($xp->query('//form[@id="edit-user-form"]//input[@name="recovery_email" and not(@disabled)]')->length===1,'Email belongs to existing Save changes form');
    check($xp->query('//form[@id="edit-user-form"]/label[input[@name="username"]]/following-sibling::*[1]/input[@name="recovery_email"]')->length===1,'Email directly follows Username');
    check($xp->query('//dialog[@id="edit-user-dialog"]//form')->length===2,'Separate recovery form removed; password reset unchanged');
    check($xp->query('//dialog[@id="edit-user-dialog"]//input[@name="verification_code"]|//button[@name="email_action"]')->length===0,'Verification input and buttons removed');
    check($xp->query('//form[@id="edit-user-form"]//input[@type="password"]')->length===0,'Email save requires no extra password input');
    check($xp->query('//form[@id="edit-user-form"]//input[@name="csrf_token" and @value="fixture-csrf"]')->length===1,'Existing save form preserves CSRF protection');
    $xp=renderEmailModal(2);check($xp->query('//label[@id="administrator-recovery-email" and @hidden]//input[@disabled]')->length===1,'Non-admin edit hides and disables email');
    $xp=renderEmailModal(1,3);check($xp->query('//input[@name="recovery_email"]|//*[@data-email-value]')->length===0,'Other managers receive no recovery email field or value');
    $xp=renderEmailModal(1,1,['recovery_email'=>'invalid-draft']);check($xp->query('//input[@name="recovery_email" and @value="invalid-draft"]')->length===1,'Validation failure preserves email draft');
    $routes=require APP_ROOT.'/routes/web.php';check(!isset($routes['/admin/settings/users/recovery-email']),'Obsolete verification endpoint removed');
    check($profileBefore===$pdo->query('SELECT id,username,password_hash,role_id,is_active,auth_version FROM users ORDER BY id')->fetchAll(),'Passwords, sessions, roles and status preserved');
    check(UserAccess::account(2)['recovery_email']==='reserved@example.invalid','Other users existing database records preserved');
    check((int)$pdo->query('SELECT amount FROM history WHERE id=1')->fetchColumn()===12345,'Transaction history preserved');
    foreach(['--csrf'=>403,'--get'=>405,'--denied'=>403,'--save'=>303] as $mode=>$expected){$output=[];$exit=0;exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__).' '.$mode,$output,$exit);$text=implode(' ',$output);check($exit===0&&str_contains($text,'HTTP '.$expected.'; otps=0'),'Existing save endpoint guard '.$mode);if($mode==='--save'){check(str_contains($text,'email_saved=1'),'Existing Save changes endpoint persists email');}}
    echo 'PASS: '.$checks.' simplified Administrator email checks (isolated database, queue and SMTP capture; no live writes).'.PHP_EOL;
}finally{removeFixture($directory);}
