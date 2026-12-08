<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ini_set('zend.exception_ignore_args','1');
define('APP_ROOT',dirname(__DIR__));
require APP_ROOT.'/app/Models/Catalog.php';
// SQLite supplies process-shared lock callbacks; production uses MariaDB GET_LOCK.
final class ProductFixturePDO extends PDO
{
    private $lockHandle = null;
    public bool $denyLock = false;
    public function __construct(string $file)
    {
        parent::__construct('sqlite:'.$file,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
        $this->exec('PRAGMA foreign_keys=ON'); $this->exec('PRAGMA busy_timeout=5000');
        $this->sqliteCreateFunction('DATABASE',static fn()=>$file);
        $this->sqliteCreateFunction('GET_LOCK',function(string $name,int $timeout) use ($file): int {
            if ($this->denyLock) { return 0; }
            $handle=fopen($file.'.lock','c'); $deadline=microtime(true)+$timeout;
            do {
                if (flock($handle,LOCK_EX|LOCK_NB)) { $this->lockHandle=$handle; if (($GLOBALS['mode']??'')==='--worker') { usleep(150000); } return 1; }
                usleep(10000);
            } while (microtime(true)<$deadline);
            fclose($handle); return 0;
        });
        $this->sqliteCreateFunction('RELEASE_LOCK',function(string $name): int {
            if (is_resource($this->lockHandle)) { flock($this->lockHandle,LOCK_UN); fclose($this->lockHandle); $this->lockHandle=null; }
            return 1;
        });
    }
    public function prepare(string $query,array $options=[]): PDOStatement|false { return parent::prepare(str_replace(' FOR UPDATE','',$query),$options); }
}
function get_db_connection(): PDO { return $GLOBALS['pdo']; }
function productCheck(bool $ok,string $message): void { if (!$ok) { throw new RuntimeException('FAIL: '.$message); } $GLOBALS['checks']++; }
function productReject(callable $action): void {
    try { $action(); } catch (InvalidArgumentException $e) { productCheck(str_contains($e->getMessage(),'product with this name'),'Clear duplicate message'); return; }
    throw new RuntimeException('FAIL: duplicate accepted');
}
function productState(): array {
    $result=[]; foreach (['products','product_variants','history'] as $table) { $result[$table]=get_db_connection()->query('SELECT * FROM '.$table.' ORDER BY id')->fetchAll(); } return $result;
}
$mode=$argv[1]??'';
if (!in_array($mode,['','--worker','--endpoint','--endpoint-native'],true)) { exit(2); }
$file=$mode==='' ? sys_get_temp_dir().'/gabols-product-test-'.bin2hex(random_bytes(8)).'.sqlite' : ($argv[2]??'');
$pdo=new ProductFixturePDO($file); $checks=0;
if ($mode==='--worker') {
    touch($file.'.ready.'.$argv[3]); $deadline=microtime(true)+10;
    while (!is_file($file.'.go') && microtime(true)<$deadline) { clearstatcache(); usleep(10000); }
    try { $id=Catalog::saveProduct((int)$argv[4],$argv[5]==='null'?null:(int)$argv[5],$argv[6],'',null,null); echo json_encode(['created'=>$id]); }
    catch (InvalidArgumentException $e) { echo json_encode(['duplicate'=>str_contains($e->getMessage(),'product with this name')]); }
    exit;
}
if (str_starts_with($mode,'--endpoint')) {
    class RoleMiddleware { public static function requireAccess(): void {} }
    class ProductImageUploadService {
        public static function store(array $file): ?string { return 'synthetic-new.png'; }
        public static function removeNewImage(?string $path): void { $_SESSION['new_image_removed']=$path==='synthetic-new.png'; }
    }
    function validate_csrf_token(string $token): void { if ($token!=='fixture') { throw new InvalidArgumentException('Invalid security token.'); } }
    function flash_message(string $type,string $text): void { $_SESSION['flash_message']=['type'=>$type,'text'=>$text]; }
    function render_json(array $payload,int $status=200): never { http_response_code($status); echo json_encode($payload+['status'=>$status,'new_image_removed'=>$_SESSION['new_image_removed']??false]); exit; }
    function redirect(string $path): never { echo json_encode(['redirect'=>$path,'notice'=>$_SESSION['flash_message'],'new_image_removed'=>$_SESSION['new_image_removed']??false]); exit; }
    require APP_ROOT.'/app/Controllers/ManagementController.php';
    $_SERVER['REQUEST_METHOD']='POST'; $_SERVER['HTTP_X_GABOLS_PRODUCT_MODAL']=$mode==='--endpoint'?'1':'0';
    $_POST=['csrf_token'=>'fixture','product_id'=>'0','category_id'=>'1','name'=>' LATTE ','description'=>''];
    (new ManagementController())->saveProduct(); exit;
}
function productChild(array $arguments): array {
    $process=proc_open([PHP_BINARY,__FILE__,...$arguments],[1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if (!is_resource($process)) { throw new RuntimeException('Cannot start fixture process'); }
    return [$process,$pipes];
}
function productChildResult(array $child): array {
    [$process,$pipes]=$child; $output=stream_get_contents($pipes[1]); $error=stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]); $exit=proc_close($process);
    productCheck($exit===0 && $error==='', 'Child process completed cleanly');
    return json_decode($output,true,512,JSON_THROW_ON_ERROR);
}
try {
    $pdo->exec('CREATE TABLE categories(id INTEGER PRIMARY KEY,name TEXT,is_active INTEGER DEFAULT 1)');
    $pdo->exec('CREATE TABLE products(id INTEGER PRIMARY KEY AUTOINCREMENT,category_id INTEGER REFERENCES categories(id),name TEXT,description TEXT,base_price NUMERIC,image_path TEXT,is_active INTEGER DEFAULT 1)');
    $pdo->exec('CREATE TABLE product_variants(id INTEGER PRIMARY KEY AUTOINCREMENT,product_id INTEGER REFERENCES products(id),size TEXT,flavor TEXT,price NUMERIC,is_active INTEGER DEFAULT 1)');
    $pdo->exec('CREATE TABLE history(id INTEGER PRIMARY KEY,variant_id INTEGER REFERENCES product_variants(id),name_snapshot TEXT,amount NUMERIC)');
    $pdo->exec("INSERT INTO categories VALUES(1,'Drinks',1),(2,'Other',1)");
    $latte=Catalog::saveProduct(0,1,' Latte ','original','100.00','original.png');
    $pdo->exec("INSERT INTO history VALUES(1,1,'Latte',100)");
    $before=productState();
    foreach (['latte',' LATTE ',"\tLaTtE\n"] as $name) { productReject(fn()=>Catalog::saveProduct(0,1,$name,'','200.00','new.png')); }
    productCheck(productState()===$before,'Rejected creates preserve products, variants, images and sale snapshots');
    $other=Catalog::saveProduct(0,2,'latte','',null,null);
    productCheck($other!==$latte,'Same name allowed in a different category');
    $before=productState();
    productReject(fn()=>Catalog::saveProduct($other,1,'LATTE','changed','500.00','new.png'));
    productCheck(productState()===$before,'Rejected category/name edit is atomic');
    Catalog::saveProduct($latte,1,'LATTE','edited',null,null);
    productCheck(Catalog::product($latte)['image_path']==='original.png' && (float)$pdo->query('SELECT price FROM product_variants WHERE id=1')->fetchColumn()===100.0,'Unchanged identity excludes itself and preserves variant/image');
    Catalog::saveProduct($latte,1,'Renamed Latte','edited','125.00',null);
    productCheck((float)$pdo->query('SELECT price FROM product_variants WHERE id=1')->fetchColumn()===125.0,'Existing legacy price/default variant behavior preserved');
    Catalog::saveProduct(0,1,'Latte','',null,null);
    $uncategorized=Catalog::saveProduct(0,null,'Uncategorized sample','',null,null);
    productReject(fn()=>Catalog::saveProduct(0,null,' uncategorized SAMPLE ','',null,null));
    $pdo->exec('UPDATE products SET is_active=0 WHERE id='.$uncategorized);
    productReject(fn()=>Catalog::saveProduct(0,null,'UNCATEGORIZED SAMPLE','',null,null));
    Catalog::saveProduct(0,1,'CAFÉ','',null,null);
    productReject(fn()=>Catalog::saveProduct(0,1,'café','',null,null));
    $pdo->prepare('INSERT INTO products(category_id,name,base_price) VALUES(1,?,0)')->execute(["\t Legacy Name \n"]);
    productReject(fn()=>Catalog::saveProduct(0,1,'legacy name','',null,null));
    $pdo->exec("INSERT INTO products(category_id,name,base_price) VALUES(1,' LATTE ',0)");
    $before=productState(); productReject(fn()=>Catalog::saveProduct(0,1,'Latte','',null,null));
    productCheck(productState()===$before,'Pre-existing duplicates remain untouched');
    $pdo->denyLock=true;
    try { Catalog::saveProduct(0,1,'lock denied','',null,null); throw new LogicException('Lock bypassed'); }
    catch (RuntimeException $e) { productCheck(str_contains($e->getMessage(),'busy'),'Lock acquisition fails closed'); }
    $pdo->denyLock=false;
    foreach (['--endpoint','--endpoint-native'] as $endpoint) {
        $response=productChildResult(productChild([$endpoint,$file]));
        productCheck($endpoint==='--endpoint' ? ($response['status']===422 && isset($response['errors']['name']) && str_contains($response['message'],'already exists'))
            : ($response['notice']['type']==='error' && str_contains($response['notice']['text'],'already exists')),'Duplicate error reaches modal/native form');
        productCheck($response['new_image_removed']===true,'Failed duplicate request cleans up only its new upload');
    }
    productCheck(productState()===$before,'Modal/native failures preserve all existing records');
    foreach (['create','uncategorized','edit','create-edit'] as $race) {
        $category=$race==='uncategorized'?'null':'1'; $ids=[0,0];
        if ($race==='edit' || $race==='create-edit') { $ids[0]=Catalog::saveProduct(0,1,$race.' source A','',null,null); }
        if ($race==='edit') { $ids[1]=Catalog::saveProduct(0,1,$race.' source B','',null,null); }
        $a=productChild(['--worker',$file,'a',(string)$ids[0],$category,$race.' race']);
        $b=productChild(['--worker',$file,'b',(string)$ids[1],$category,' '.strtoupper($race).' RACE ']);
        $deadline=microtime(true)+10;
        while ((!is_file($file.'.ready.a') || !is_file($file.'.ready.b')) && microtime(true)<$deadline) { clearstatcache(); usleep(10000); }
        productCheck(is_file($file.'.ready.a') && is_file($file.'.ready.b'),'Both submissions ready before race'); touch($file.'.go');
        $results=[productChildResult($a),productChildResult($b)];
        productCheck(count(array_filter($results,static fn($r)=>isset($r['created'])))===1 && count(array_filter($results,static fn($r)=>($r['duplicate']??false)))===1,'Concurrent '.$race.' accepts exactly one identity');
        foreach (['.ready.a','.ready.b','.go'] as $suffix) { unlink($file.$suffix); }
    }
    productCheck($pdo->query('SELECT name_snapshot,amount FROM history WHERE id=1')->fetch()===['name_snapshot'=>'Latte','amount'=>100],'Historical sale remains unchanged');
    echo 'PASS: '.$checks.' product validation, popup transport, history and concurrent create/edit checks (isolated SQLite; no live writes).'.PHP_EOL;
} finally {
    $pdo=null;
    gc_collect_cycles();
    foreach (['','.lock','.ready.a','.ready.b','.go','-journal'] as $suffix) { if (is_file($file.$suffix)) { unlink($file.$suffix); } }
}
