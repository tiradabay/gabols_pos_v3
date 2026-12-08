<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
define('GABOLS_MIGRATION_LIBRARY_ONLY',true);
require __DIR__.'/migrate.php';
$p=get_db_connection();
if($p->query('SELECT DATABASE()')->fetchColumn()!=='gabols_pos_v2'){throw new RuntimeException('Cost migration is restricted to gabols_pos_v2.');}
$id='008_ingredient_costing';
$mode=$argv[1]??'--check';
if(!in_array($mode,['--check','--apply','--rollback'],true)){throw new InvalidArgumentException('Use --check, --apply, or --rollback.');}
if(!extension_loaded('bcmath')){throw new RuntimeException('BCMath is required for exact inventory costs.');}
if((int)$p->query("SELECT GET_LOCK('gabols_pos_v2_cost_migration',10)")->fetchColumn()!==1){throw new RuntimeException('Another cost migration is running.');}
try{
    foreach(['ingredients','ingredient_movements','inventory_deduction_claims','recipes','cashier_orders','cashier_payments']as$t){
        $q=$p->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');$q->execute([$t]);
        if($q->fetchColumn()!=='InnoDB'){throw new RuntimeException('Missing or incompatible InnoDB table: '.$t);}
    }
    if(!phase2MigrationApplied($p,'007_cash_checkout_tax')){throw new RuntimeException('Migration 007 must already be applied.');}
    $definitions=['ingredients'=>['average_unit_cost'=>'decimal(28,12) unsigned'],'ingredient_movements'=>['purchase_cost'=>'decimal(20,2) unsigned','unit_cost'=>'decimal(28,12) unsigned','total_cost'=>'decimal(44,15) unsigned'],'inventory_deduction_claims'=>['ingredient_cost'=>'decimal(44,15) unsigned','cost_recorded_at'=>'timestamp']];
    $present=0;$expected=0;
    foreach($definitions as$t=>$columns){$existing=$p->query('SHOW COLUMNS FROM '.$t)->fetchAll(PDO::FETCH_UNIQUE);foreach($columns as$c=>$type){++$expected;if(isset($existing[$c])){++$present;if(strtolower($existing[$c]['Type'])!==$type||$existing[$c]['Null']!=='YES'){throw new RuntimeException('Incompatible costing column: '.$t.'.'.$c);}}}}
    $audit=(bool)$p->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ingredient_cost_adjustments'")->fetchColumn();
    if($audit){
        $auditColumns=$p->query('SHOW COLUMNS FROM ingredient_cost_adjustments')->fetchAll(PDO::FETCH_UNIQUE);
        foreach(['id'=>'bigint','ingredient_id'=>'int','stock_quantity'=>'decimal(12,3) unsigned','previous_unit_cost'=>'decimal(28,12) unsigned','new_unit_cost'=>'decimal(28,12) unsigned','stock_value'=>'decimal(20,2) unsigned','performed_by'=>'int','created_at'=>'timestamp']as$c=>$type){
            if(!isset($auditColumns[$c])||!str_starts_with(strtolower($auditColumns[$c]['Type']),$type)){throw new RuntimeException('Incompatible cost audit column: '.$c);}
        }
        if($auditColumns['id']['Key']!=='PRI'){throw new RuntimeException('Cost audit primary key is missing.');}
    }
    $applied=phase2MigrationApplied($p,$id);
    if($applied && ($present!==$expected||!$audit)){throw new RuntimeException('Registered migration has incomplete schema; restore/review its backup.');}
    if(!$applied && ($present!==0||$audit)){throw new RuntimeException('Unregistered partial costing schema; review backups before retrying.');}
    if($mode==='--check'){echo $applied?'Applied and compatible: '.$id.PHP_EOL:'Ready to apply: '.$id.PHP_EOL;exit;}
    if($mode==='--apply'&&$applied){echo 'Already applied and compatible: '.$id.PHP_EOL;exit;}
    if($mode==='--rollback'&&!$applied){echo 'Not applied; nothing to roll back.'.PHP_EOL;exit;}
    if($mode==='--rollback'&&((int)$p->query('SELECT COUNT(*) FROM ingredient_cost_adjustments')->fetchColumn()>0||(int)$p->query('SELECT COUNT(*) FROM inventory_deduction_claims WHERE cost_recorded_at IS NOT NULL')->fetchColumn()>0||(int)$p->query('SELECT COUNT(*) FROM ingredients WHERE average_unit_cost IS NOT NULL')->fetchColumn()>0||(int)$p->query('SELECT COUNT(*) FROM ingredient_movements WHERE purchase_cost IS NOT NULL')->fetchColumn()>0)&&!in_array('--confirm-cost-data-removal',$argv,true)){throw new RuntimeException('Rollback would remove saved cost history. Restore compatible application files and explicitly pass --confirm-cost-data-removal if intended.');}
    $dir=APP_ROOT.'/storage/backups/database';if(!is_dir($dir)){mkdir($dir,0770,true);}
    echo 'Schema backup: '.phase2WriteSchemaBackup($p,$dir,$id).PHP_EOL;
    $backup=phase3WriteFullDatabaseBackup($p,$dir,'gabols_pos_v2',$id);echo 'Full backup: '.$backup['path'].PHP_EOL;
    if($mode==='--apply'){phase2RunMigration($p,$id,__DIR__.'/migrations/'.$id.'.sql');echo 'Applied: '.$id.PHP_EOL;}
    else{$sql=file_get_contents(__DIR__.'/migrations/'.$id.'.rollback.sql');foreach(preg_split('/;\s*(?:\r?\n|$)/',trim($sql))as$s){if(trim($s)!==''){$p->exec($s);}}$p->prepare('DELETE FROM schema_migrations WHERE migration_id=?')->execute([$id]);echo 'Rolled back: '.$id.PHP_EOL;}
}finally{$p->query("SELECT RELEASE_LOCK('gabols_pos_v2_cost_migration')");}
