<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli' || ($argv[1]??'')!=='--rollback-only') { http_response_code(404); exit(2); }
ini_set('display_errors','0'); ini_set('zend.exception_ignore_args','1');
define('APP_ROOT',dirname(__DIR__));
require APP_ROOT.'/app/Models/Catalog.php';
final class ProductRollbackPDO extends PDO
{
    private int $depth=0;
    public function beginTransaction(): bool {
        $ok=$this->depth===0 ? parent::beginTransaction() : $this->exec('SAVEPOINT product_test_'.$this->depth)!==false;
        if ($ok) { $this->depth++; } return $ok;
    }
    public function commit(): bool {
        if ($this->depth<=1) { throw new RuntimeException('Outer test transaction must never commit.'); }
        $this->depth--; return $this->exec('RELEASE SAVEPOINT product_test_'.$this->depth)!==false;
    }
    public function rollBack(): bool {
        if ($this->depth<=1) { $this->depth=0; return parent::rollBack(); }
        $this->depth--; $this->exec('ROLLBACK TO SAVEPOINT product_test_'.$this->depth);
        return $this->exec('RELEASE SAVEPOINT product_test_'.$this->depth)!==false;
    }
    public function discard(): void { if (parent::inTransaction()) { parent::rollBack(); } $this->depth=0; }
}
function get_db_connection(): PDO { return $GLOBALS['pdo']; }
function productMariaCheck(bool $ok,string $label): void { if (!$ok) { throw new RuntimeException($label); } $GLOBALS['checks']++; }
function productMariaSnapshot(PDO $pdo,string $table): string {
    $rows=array_map('serialize',$pdo->query('SELECT * FROM `'.$table.'`')->fetchAll(PDO::FETCH_NUM)); sort($rows,SORT_STRING); return hash('sha256',serialize($rows));
}
$checks=0; $before=[]; $failure=null;
try {
    $config=(static fn(): array=>require APP_ROOT.'/config/database.php')();
    if ($config['host']!=='127.0.0.1' || (string)$config['port']!=='3306' || $config['database']!=='gabols_pos_v2') { throw new RuntimeException('Unexpected local database target.'); }
    $dsn='mysql:host=127.0.0.1;port=3306;dbname=gabols_pos_v2;charset=utf8mb4';
    $options=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_STRINGIFY_FETCHES=>true];
    $pdo=new ProductRollbackPDO($dsn,$config['username'],$config['password'],$options);
    $other=new PDO($dsn,$config['username'],$config['password'],$options);
    $pdo->exec('SET SESSION innodb_lock_wait_timeout=5');
    foreach (['categories','products','product_variants','cashier_order_items','cashier_payments'] as $table) { $before[$table]=productMariaSnapshot($pdo,$table); }
    $lockName='gabols.products.'.sha1((string)$pdo->query('SELECT DATABASE()')->fetchColumn());
    $pdo->beginTransaction();
    $tag='duplicate-test-'.bin2hex(random_bytes(6));
    $q=$pdo->prepare('INSERT INTO categories(name,is_active) VALUES(?,1)'); $q->execute([$tag]); $category=(int)$pdo->lastInsertId();
    $q->execute([$tag.' other']); $otherCategory=(int)$pdo->lastInsertId();
    $id=Catalog::saveProduct(0,$category,$tag.' Latte','','12.50',null);
    foreach ([[$category,' '.strtoupper($tag).' LATTE '],[$category,"\t".$tag." latte\n"]] as [$cat,$name]) {
        try { Catalog::saveProduct(0,$cat,$name,'','20.00',null); throw new RuntimeException('MariaDB accepted duplicate product.'); }
        catch (InvalidArgumentException $e) { productMariaCheck(str_contains($e->getMessage(),'product with this name'),'Unexpected duplicate error.'); }
    }
    $moved=Catalog::saveProduct(0,$otherCategory,$tag.' Latte','',null,null);
    try { Catalog::saveProduct($moved,$category,$tag.' LATTE','changed','100.00',null); throw new RuntimeException('MariaDB accepted duplicate edit.'); }
    catch (InvalidArgumentException $e) { productMariaCheck((int)Catalog::product($moved)['category_id']===$otherCategory,'Rejected edit changed original category.'); }
    Catalog::saveProduct($id,$category,$tag.' Latte','edited',null,null);
    productMariaCheck(Catalog::product($id)['description']==='edited','Non-duplicate edit failed.');
    $q=$pdo->prepare('SELECT price FROM product_variants WHERE product_id=?'); $q->execute([$id]);
    productMariaCheck($q->fetchColumn()==='12.50','Rejected/metadata edits changed variant price.');
    Catalog::saveProduct(0,null,$tag.' Uncategorized','',null,null);
    try { Catalog::saveProduct(0,null,' '.strtoupper($tag).' UNCATEGORIZED ','',null,null); throw new RuntimeException('MariaDB accepted Uncategorized duplicate.'); }
    catch (InvalidArgumentException $e) { productMariaCheck(str_contains($e->getMessage(),'product with this name'),'Uncategorized validation failed.'); }
    $q=$pdo->prepare('SELECT GET_LOCK(?,0)'); $q->execute([$lockName]); productMariaCheck((int)$q->fetchColumn()===1,'Product lock was not released after validation.');
    $q=$other->prepare('SELECT GET_LOCK(?,0)'); $q->execute([$lockName]); productMariaCheck((int)$q->fetchColumn()===0,'Second MariaDB connection bypassed save lock.');
    $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lockName]);
    $q->execute([$lockName]); productMariaCheck((int)$q->fetchColumn()===1,'Second connection could not proceed after lock release.');
    $other->prepare('SELECT RELEASE_LOCK(?)')->execute([$lockName]);
} catch (Throwable $e) {
    $failure=$e instanceof PDOException ? 'SQLSTATE '.$e->getCode().' driver '.(int)($e->errorInfo[1]??0) : $e->getMessage();
} finally {
    if (isset($pdo)) {
        $pdo->discard();
        if (isset($lockName)) { $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lockName]); if (isset($other)) { $other->prepare('SELECT RELEASE_LOCK(?)')->execute([$lockName]); } }
        foreach ($before as $table=>$hash) { if (productMariaSnapshot($pdo,$table)!==$hash) { $failure='Original data verification failed.'; } else { $checks++; } }
    }
}
if ($failure!==null) { fwrite(STDERR,'FAIL: '.$failure.PHP_EOL); exit(1); }
echo 'PASS: '.$checks.' MariaDB duplicate validation, native connection-lock and data-integrity checks; all fixture writes rolled back.'.PHP_EOL;
