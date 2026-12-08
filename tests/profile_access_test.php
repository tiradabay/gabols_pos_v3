<?php
declare(strict_types=1);

// Real HTTP, login, sessions, middleware, routes, controllers and profile uploads;
// only the database/SQL dialect and private storage are isolated test fixtures.
define('APP_ROOT', dirname(__DIR__));
define('APP_NAME', 'Profile route test');
date_default_timezone_set('UTC');
final class ProfileFixturePDO extends PDO
{
    public function __construct(string $file)
    {
        parent::__construct('sqlite:'.$file, null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
        $this->sqliteCreateFunction('NOW', static fn(...$unused) => gmdate('Y-m-d H:i:s'));
        $this->exec('PRAGMA foreign_keys=ON');
    }
    private function sql(string $query): string
    {
        if (str_contains($query,'information_schema.COLUMNS')) { return 'SELECT 8'; }
        if (str_contains($query,'HEX(WEIGHT_STRING(')) { return 'SELECT lower(?)'; }
        return str_replace(' FOR UPDATE','',$query);
    }
    public function query(string $query,?int $mode=null,mixed ...$args): PDOStatement|false
    { return $mode===null?parent::query($this->sql($query)):parent::query($this->sql($query),$mode,...$args); }
    public function prepare(string $query,array $options=[]): PDOStatement|false { return parent::prepare($this->sql($query),$options); }
}
function get_db_connection(): PDO { return $GLOBALS['fixturePdo']; }
function e(string $value): string { return htmlspecialchars($value,ENT_QUOTES,'UTF-8'); }
function app_url(string $path=''): string { return DeploymentUrl::to(APP_BASE_URL,$path); }
function redirect(string $path): never { header('Location: '.app_url($path));exit; }
// Same CSRF helpers used by bootstrap; normal session rotation is exercised below.
function generate_csrf_token(): string { if(empty($_SESSION['csrf_token'])){$_SESSION['csrf_token']=bin2hex(random_bytes(32));}return $_SESSION['csrf_token']; }
function validate_csrf_token(string $token): void { if(empty($_SESSION['csrf_token'])||!hash_equals($_SESSION['csrf_token'],$token)){throw new InvalidArgumentException('Invalid security token.');} }
require APP_ROOT.'/app/Helpers/Validation.php';
require APP_ROOT.'/app/Helpers/Response.php';
require APP_ROOT.'/app/Services/SessionSecurity.php';
require APP_ROOT.'/app/Services/AdminProfileService.php';
require APP_ROOT.'/app/Services/StoreInformationService.php';
require APP_ROOT.'/app/Services/AdminSettingsService.php';
require APP_ROOT.'/app/Services/AuthenticationService.php';
require APP_ROOT.'/app/Models/User.php';
require APP_ROOT.'/app/Middleware/AuthMiddleware.php';
require APP_ROOT.'/app/Middleware/RoleMiddleware.php';
require APP_ROOT.'/app/Controllers/AuthController.php';
require APP_ROOT.'/app/Controllers/CashierProfileController.php';
require APP_ROOT.'/app/Controllers/AdminSettingsController.php';

if(PHP_SAPI==='cli-server'){
    $root=getenv('GABOLS_PROFILE_HTTP_FIXTURE');
    if(!is_string($root)||!is_dir($root)||!is_file($root.'/fixture.sqlite')){http_response_code(403);exit;}
    define('APP_BASE_URL',(string)getenv('GABOLS_PROFILE_HTTP_BASE'));
    ini_set('session.save_path',$root.'/sessions');
    putenv('APP_LOGIN_THROTTLE_DIR='.$root.'/login');putenv('APP_ADMIN_CONFIRM_THROTTLE_DIR='.$root.'/confirm');
    $fixturePdo=new ProfileFixturePDO($root.'/fixture.sqlite');SessionSecurity::start();
    $path=DeploymentUrl::requestPath($_SERVER['REQUEST_URI'],APP_BASE_URL);$routes=require APP_ROOT.'/routes/web.php';$route=$routes[$path]??null;
    if(!$route){http_response_code(404);exit;}
    $class=$route['controller'];
    if(!in_array($class,['AuthController','CashierProfileController','AdminSettingsController'],true)){AuthMiddleware::requireLogin();http_response_code(501);exit;}
    $controller=$class==='CashierProfileController'?new CashierProfileController(new AdminProfileService($root.'/profiles')):new $class();
    $controller->{$route['method']}();return;
}
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
ini_set('zend.exception_ignore_args','1');
$directory=sys_get_temp_dir().'/gabols-profile-http-'.bin2hex(random_bytes(8));mkdir($directory,0700);mkdir($directory.'/sessions',0700);
$fixturePdo=new ProfileFixturePDO($directory.'/fixture.sqlite');
$fixturePdo->exec('CREATE TABLE roles(id INTEGER PRIMARY KEY,name TEXT,slug TEXT,permissions TEXT,scope TEXT,is_system INTEGER)');
$fixturePdo->exec('CREATE TABLE users(id INTEGER PRIMARY KEY,full_name TEXT,username TEXT UNIQUE,password_hash TEXT,role TEXT,role_id INTEGER REFERENCES roles(id),is_active INTEGER DEFAULT 1,deleted_at TEXT,auth_version INTEGER DEFAULT 1,recovery_invalidated_at TEXT,recovery_email TEXT,recovery_email_verified_at TEXT,last_login_at TEXT,created_at TEXT DEFAULT CURRENT_TIMESTAMP,updated_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$fixturePdo->exec('CREATE TABLE password_reset_otps(id INTEGER PRIMARY KEY,user_id INTEGER,purpose TEXT,is_consumed INTEGER DEFAULT 0)');
$password=bin2hex(random_bytes(16));$hash=password_hash($password,PASSWORD_DEFAULT);
$roles=[[1,'Admin','admin','all',array_keys(UserAccess::PERMISSIONS),1],[2,'Cashier','cashier','own',['dashboard','pos','orders','payments'],1],
    [3,'Manager','manager','all',['dashboard','reports','products','inventory'],0],[4,'Future Own','future-own','own',[],0],
    [5,'Future All','future-all','all',[],0],[6,'User Manager','user-manager','all',['user_management'],0]];
$q=$fixturePdo->prepare('INSERT INTO roles VALUES(?,?,?,?,?,?)');
$u=$fixturePdo->prepare('INSERT INTO users(id,full_name,username,password_hash,role,role_id) VALUES(?,?,?,?,?,?)');
$image=base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII=');
foreach($roles as $r){$q->execute([$r[0],$r[1],$r[2],json_encode($r[4]),$r[3],$r[5]]);$u->execute([$r[0],$r[1],'fixture.'.$r[0],$hash,$r[3]==='all'?'admin':'cashier',$r[0]]);$folder=$directory.'/profiles/'.$r[0];mkdir($folder,0700,true);$token=str_pad((string)$r[0],32,'0');file_put_contents($folder.'/'.$token.'.png',$image);file_put_contents($folder.'/profile.json',json_encode(['picture'=>$token.'.png']));}
$fixturePdo->exec("UPDATE users SET recovery_email='protected@example.invalid' WHERE id=1");file_put_contents($directory.'/upload.png',$image);
$socket=stream_socket_server('tcp://127.0.0.1:0',$errno,$error);if(!$socket){throw new RuntimeException('Test port unavailable');}$address=stream_socket_get_name($socket,false);fclose($socket);
define('APP_BASE_URL','http://'.$address);
putenv('GABOLS_PROFILE_HTTP_FIXTURE='.$directory);putenv('GABOLS_PROFILE_HTTP_BASE='.APP_BASE_URL);
$process=proc_open([PHP_BINARY,'-d','display_errors=0','-S',$address,'-t',$directory,__FILE__],[0=>['pipe','r'],1=>['file',$directory.'/server.log','a'],2=>['file',$directory.'/server.log','a']],$pipes,APP_ROOT);
if(!is_resource($process)){throw new RuntimeException('Test server failed');}fclose($pipes[0]);
$checks=0;$httpChecks=0;
function check(bool $condition,string $label): void { if(!$condition){throw new RuntimeException('FAIL: '.$label);} $GLOBALS['checks']++; }
function client(): CurlHandle { $h=curl_init();curl_setopt_array($h,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_COOKIEFILE=>'',CURLOPT_CONNECTTIMEOUT=>2,CURLOPT_TIMEOUT=>10,CURLOPT_FOLLOWLOCATION=>false]);return $h; }
function request(CurlHandle $h,string $path,?array $post=null,bool $json=false): array
{
    $headers=[];curl_setopt_array($h,[CURLOPT_URL=>APP_BASE_URL.$path,CURLOPT_HTTPHEADER=>$json?['Accept: application/json']:[],CURLOPT_HEADERFUNCTION=>static function($h,$line)use(&$headers){if(str_contains($line,':')){[$name,$value]=explode(':',$line,2);$headers[strtolower(trim($name))]=trim($value);}return strlen($line);}]);
    if($post===null){curl_setopt($h,CURLOPT_HTTPGET,true);}else{curl_setopt($h,CURLOPT_POST,true);$multipart=(bool)array_filter($post,static fn($v)=>$v instanceof CURLFile);curl_setopt($h,CURLOPT_POSTFIELDS,$multipart?$post:http_build_query($post));}
    $body=curl_exec($h);if(!is_string($body)){throw new RuntimeException('HTTP request failed at '.$path);}
    return ['status'=>curl_getinfo($h,CURLINFO_HTTP_CODE),'body'=>$body,'headers'=>$headers];
}
function status(array $response,int $expected,string $label): void { check($response['status']===$expected,$label.' HTTP '.$expected.' (received '.$response['status'].')');$GLOBALS['httpChecks']++; }
function document(string $html): DOMXPath { $d=new DOMDocument();$previous=libxml_use_internal_errors(true);$d->loadHTML($html);libxml_clear_errors();libxml_use_internal_errors($previous);return new DOMXPath($d); }
function token(array $response): string { $value=document($response['body'])->evaluate('string(//input[@name="csrf_token"]/@value)');check($value!=='','Page provides CSRF token');return $value; }
function login(int $id,string $password): CurlHandle { $h=client();$csrf=token(request($h,'/login'));$r=request($h,'/login/process',['csrf_token'=>$csrf,'username'=>'fixture.'.$id,'password'=>$password]);status($r,302,'Normal login');check(($r['headers']['location']??'')!==app_url('/login'),'Login authenticated synthetic account');return $h; }
function cleanup(string $path): void
{
    $root=strtolower(str_replace('\\','/',(string)realpath($GLOBALS['directory']))).'/';$target=strtolower(str_replace('\\','/',(string)realpath($path))).'/';
    if($root==='/'||!str_starts_with($target,$root)){throw new RuntimeException('Fixture cleanup escaped its directory');}
    foreach(scandir($path)?:[] as $name){if($name==='.'||$name==='..'){continue;}$file=$path.'/'.$name;if(is_dir($file)){cleanup($file);}elseif(!unlink($file)){throw new RuntimeException('Fixture file cleanup failed');}}
    // Windows can briefly retain a deleted SQLite/log handle after server exit.
    for($attempt=0;$attempt<20;$attempt++){if(@rmdir($path)){return;}usleep(50000);}
    throw new RuntimeException('Fixture directory cleanup failed');
}
try{
    $ready=false;for($i=0;$i<50;$i++){$s=@stream_socket_client('tcp://'.$address,$e,$m,0.1);if($s){fclose($s);$ready=true;break;}usleep(100000);}check($ready,'Isolated HTTP server starts');
    $anonymous=client();status(request($anonymous,'/account/profile',null,true),401,'Anonymous profile');curl_close($anonymous);
    $clients=[];
    foreach($roles as $role){
        $id=$role[0];$h=login($id,$password);$clients[$id]=$h;$original=UserAccess::account($id);
        foreach(['/account/profile','/cashier/profile','/admin/settings/profile'] as $path){$page=request($h,$path);status($page,200,$role[1].' profile alias');check(str_contains($page['body'],$role[1]),'Assigned role name displayed');$view=document($page['body']);check($view->query('//form[@action="'.app_url('account/profile/save').'"]')->length===1,'One shared profile form');check($view->query('//input[@name="user_id" or @name="role_id" or @name="permissions" or @name="recovery_email"]')->length===0,'Profile exposes no account selectors or protected recovery field');}
        $csrf=token($page);
        foreach(['/account/profile/picture','/cashier/profile/picture','/admin/settings/profile/picture'] as $path){$r=request($h,$path.'?v='.str_pad((string)$id,32,'0'));status($r,200,'Own image across aliases');check(hash_equals(hash('sha256',$image),hash('sha256',$r['body'])),'Only own image returned');}
        foreach(['/account/profile/save','/cashier/profile/save','/admin/settings/profile/save'] as $path){$r=request($h,$path,['csrf_token'=>$csrf,'full_name'=>'Updated '.$role[1]]);status($r,303,'Own profile save across aliases');check(($r['headers']['location']??'')===app_url('account/profile'),'Save redirects to shared profile');}
        check(UserAccess::account($id)['full_name']==='Updated '.$role[1],'Display name persisted');
        foreach(['user_id'=>'1','id'=>'1','username'=>'changed','role_id'=>'1','permissions'=>['settings'],'is_active'=>'0','recovery_email'=>'other@example.invalid','password_hash'=>'changed'] as $field=>$value){status(request($h,'/account/profile/save',['csrf_token'=>$csrf,'full_name'=>'Rejected',$field=>$value]),403,'Reject privileged/target field '.$field);}
        status(request($h,'/account/profile/save',['csrf_token'=>'invalid','full_name'=>'Rejected']),403,'Profile CSRF');
        status(request($h,'/account/profile?user_id=1'),403,'Profile target query');
        status(request($h,'/account/profile/picture?user_id=1'),403,'Image target query');
        status(request($h,'/account/profile/save'),405,'Profile save method');
        status(request($h,'/account/profile',['csrf_token'=>$csrf]),405,'Profile read method');
        status(request($h,'/account/profile/save',['csrf_token'=>$csrf,'full_name'=>'Updated '.$role[1],'avatar'=>new CURLFile($directory.'/upload.png','image/png','avatar.png')]),403,'Reject unsupported uploaded field');
        $r=request($h,'/account/profile/save',['csrf_token'=>$csrf,'full_name'=>'Updated '.$role[1],'profile_picture'=>new CURLFile($directory.'/upload.png','image/png','avatar.png')]);status($r,303,'Actual own profile picture upload');
        $metadata=json_decode(file_get_contents($directory.'/profiles/'.$id.'/profile.json'),true);$picture=pathinfo($metadata['picture'],PATHINFO_FILENAME);status(request($h,'/account/profile/picture?v='.$picture),200,'Uploaded picture accessible');
        foreach(['/account/security','/admin/settings/security'] as $path){$r=request($h,$path);status($r,200,'Account Security stays accessible');check(document($r['body'])->query('//a[@href="'.app_url('account/profile').'"]')->length===1,'Security provides Edit Profile access even without module permissions');}
        status(request($h,'/account/security/password',['csrf_token'=>'invalid']),403,'Change Password CSRF stays enforced');
        status(request($h,'/account/security/password',['csrf_token'=>$csrf,'user_id'=>'1']),403,'Change Password account ownership stays enforced');
        if(!in_array('settings',$role[4],true)){status(request($h,'/admin/settings/store'),403,'System settings remain gated');}
        if(!in_array('user_management',$role[4],true)){status(request($h,'/admin/settings/users'),403,'User Management remains gated');}
        else{$users=request($h,'/admin/settings/users');status($users,200,'Permitted User Management');check(document($users['body'])->query('//input[@name="recovery_email"]')->length===($id===1?1:0),'Only protected Administrator can view recovery email');}
        $after=UserAccess::account($id);foreach(['username','password_hash','role_id','role_permissions','is_active','auth_version','recovery_email'] as $key){check($after[$key]===$original[$key],'Profile cannot mutate protected field '.$key);}
    }
    $sample=UserAccess::account(3);$permissions=array_keys(UserAccess::PERMISSIONS);
    foreach(['all','own'] as $scope){for($mask=0;$mask<(1<<count($permissions));$mask++){$selected=array_values(array_filter($permissions,static fn($p,$i)=>(bool)($mask&(1<<$i)),ARRAY_FILTER_USE_BOTH));$user=array_replace($sample,['role_scope'=>$scope,'role_slug'=>'future-profile-role','role_permissions'=>json_encode($selected)]);foreach(['/account/profile','/account/profile/save','/account/profile/picture'] as $path){check(UserAccess::allowsPath($user,$path),'Future role permission combination retains own profile access');}}}
    check(!UserAccess::allowsPath($sample,'/account/profile/1'),'No account-selecting profile route');
    $h=$clients[3];$csrf=token(request($h,'/account/security'));$newPassword=bin2hex(random_bytes(16));$fixturePdo->exec("INSERT INTO password_reset_otps VALUES(1,3,'password_reset',0)");
    $r=request($h,'/account/security/password',['csrf_token'=>$csrf,'current_password'=>$password,'password'=>$newPassword,'password_confirmation'=>$newPassword]);status($r,303,'Actual own password change');check(password_verify($newPassword,UserAccess::account(3)['password_hash']),'Password updated only for authenticated account');check((int)$fixturePdo->query('SELECT is_consumed FROM password_reset_otps WHERE id=1')->fetchColumn()===1,'Password change consumes recovery code');status(request($h,'/account/profile',null,true),401,'Password change invalidates session');
    $fixturePdo->exec('UPDATE users SET is_active=0 WHERE id=6');status(request($clients[6],'/account/profile',null,true),401,'Inactive account loses profile access');
    check(UserAccess::account(1)['recovery_email']==='protected@example.invalid','Protected recovery email unchanged');
    foreach($clients as $h){curl_close($h);}
    echo 'PASS: '.$checks.' profile checks, including '.$httpChecks.' actual HTTP/login/upload/security responses (isolated data; no live writes).'.PHP_EOL;
}finally{
    foreach($clients??[] as $client){curl_reset($client);curl_close($client);}
    unset($client,$clients,$h,$anonymous);
    proc_terminate($process);proc_close($process);$q=null;$u=null;$fixturePdo=null;gc_collect_cycles();
    cleanup($directory);putenv('GABOLS_PROFILE_HTTP_FIXTURE');putenv('GABOLS_PROFILE_HTTP_BASE');
}
