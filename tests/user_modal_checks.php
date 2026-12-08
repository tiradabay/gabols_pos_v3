<?php
declare(strict_types=1);
// Run through user_management_test.php --user-modals; uses isolated fixtures only.
if (PHP_SAPI !== 'cli' || ($probe ?? '') !== '--user-modals') { http_response_code(404); exit; }
require APP_ROOT.'/app/Controllers/AdminSettingsController.php';
define('APP_NAME', 'Users modal verification');

function usersControllerView(int $id = 0, string $error = '', ?array $values = null, string $form = ''): DOMXPath
{
    sessionFor(1); SessionSecurity::currentAccount();
    $controller = (new ReflectionClass(AdminSettingsController::class))->newInstanceWithoutConstructor();
    $method = new ReflectionMethod($controller, 'usersView');
    ob_start();
    try { $method->invoke($controller, UserAccess::account(1), $id, $error, $values, $form); }
    finally { $html = ob_get_clean(); }
    $document = new DOMDocument(); $prior = libxml_use_internal_errors(true);
    $document->loadHTML($html); libxml_clear_errors(); libxml_use_internal_errors($prior);
    return new DOMXPath($document);
}

$xp = usersControllerView();
check($xp->query('//dialog[@id="add-user-dialog"]//select[@name="role_id"]/option[@value="1"]')->length === 0, 'Initial Admin role excluded from Add User');
check($xp->query('//dialog[@id="edit-user-dialog"]//select[@name="role_id"]/option[@value="1"]')->length === 1, 'Existing Admin role retained in Edit User');
check($xp->query('//dialog[@id="add-user-dialog"]//select[@name="role_id"]/option[@value="2"]')->length === 1, 'Cashier remains available');
$existingUsers = $pdo->query('SELECT * FROM users ORDER BY id')->fetchAll();
foreach (['1','0'] as $active) {
    rejects(fn()=>AdminSettingsService::saveUser(1,0,profile('blocked.admin','admin',$active)+['password'=>$password,'password_confirmation'=>$password]), 'Additional Admin');
}
check($pdo->query('SELECT * FROM users ORDER BY id')->fetchAll() === $existingUsers, 'Rejected Admin creation preserves every existing account');
$existingAdmin = AdminSettingsService::user(1,1);
AdminSettingsService::saveUser(1,1,array_map('strval',array_intersect_key($existingAdmin,array_flip(['full_name','username','role_id','is_active']))));
check($pdo->query('SELECT * FROM users ORDER BY id')->fetchAll() === $existingUsers, 'Existing administrator can still save unchanged profile');
$adminView = usersControllerView(1);
check($adminView->query('//form[@id="edit-user-form"]//input[@readonly and @value="Admin" and not(@hidden)]')->length === 1, 'Admin role rendered as locked text');
check($adminView->query('//form[@id="edit-user-form"]//input[@readonly and @value="Active" and not(@hidden)]')->length === 1, 'Admin status rendered as locked text');
check($adminView->query('//form[@id="edit-user-form"]//select[@hidden]')->length === 2, 'Administrator dropdowns hidden');
foreach ([['role_id'=>'2'], ['is_active'=>'0']] as $tamper) {
    rejects(fn()=>AdminSettingsService::saveUser(2,1,array_replace(profile('admin.one','admin'),$tamper)), 'administrator must');
}
check($pdo->query('SELECT * FROM users ORDER BY id')->fetchAll() === $existingUsers, 'Tampering cannot alter administrator or revoke its session');
$editedAdmin = profile('admin.renamed','admin'); $editedAdmin['full_name'] = 'Updated administrator';
AdminSettingsService::saveUser(2,1,$editedAdmin);
check(UserAccess::account(1)['full_name'] === 'Updated administrator' && UserAccess::account(1)['username'] === 'admin.renamed', 'Administrator name and username stay editable');
AdminSettingsService::saveUser(2,1,array_map('strval',array_intersect_key($existingAdmin,array_flip(['full_name','username','role_id','is_active']))));
$nonAdminView = usersControllerView(3);
check($nonAdminView->query('//form[@id="edit-user-form"]//select[not(@hidden)]')->length === 2, 'Non-admin retains normal role/status dropdowns');
check($nonAdminView->query('//form[@id="edit-user-form"]//input[@data-locked-admin-field and @hidden]')->length === 2, 'Locked fields hidden for non-admin');
$adminView = usersControllerView(1,'Rejected edit',profile('admin.one','cashier','0'),'edit_user');
check($adminView->query('//form[@id="edit-user-form"]//select[@name="role_id"]/option[@selected and @value="1"]')->length === 1
    && $adminView->query('//form[@id="edit-user-form"]//select[@name="is_active"]/option[@selected and @value="1"]')->length === 1, 'Rejected form restores stored administrator access fields');
check($xp->query('//dialog[@class="settings-user-dialog"]')->length === 3, 'Shared Add, Edit and Delete dialogs');
check($xp->query('//form[contains(@action,"settings/users/") and not(ancestor::dialog)]')->length === 0, 'No inline user forms');
check($xp->query('//dialog[@data-open-on-load]')->length === 0, 'List initially shows no dialog');
check($xp->query('//td/div/button[@data-edit-user]')->length === 3, 'Every row has modal Edit action');
check($xp->query('//td/div/button[@data-delete-user]')->length === 1, 'Only eligible non-admin row has Delete action');
foreach ([1,2] as $protectedId) {
    check($xp->query('//button[@data-delete-user and @data-user-id="'.$protectedId.'"]')->length === 0, 'Protected Administrator has no Delete button');
    check($xp->query('//button[@data-edit-user and @data-user-id="'.$protectedId.'"]')->length === 1, 'Protected Administrator retains Edit');
}
check($xp->query('//button[@data-delete-user and @data-user-id="3" and not(@disabled)]')->length === 1, 'Other eligible user retains enabled Delete');
$protectedUser = UserAccess::account(2);
rejects(fn()=>AdminSettingsService::deleteUser(1,2,$password), 'protected Administrator');
check(UserAccess::account(2) === $protectedUser, 'Rejected protected deletion preserves account and session version');
foreach ($xp->query('//dialog[@class="settings-user-dialog"]//form') as $form) {
    check($form->getAttribute('method') === 'post', 'Mutation form uses POST');
    check($xp->evaluate('string(.//input[@name="csrf_token"]/@value)', $form) === 'synthetic-csrf', 'Each isolated form has CSRF token');
    check($xp->query('.//form', $form)->length === 0, 'Forms are not nested');
}
check($xp->query('//dialog[@id="delete-user-dialog"]//button[@type="button" and text()="Cancel"]')->length === 1, 'Delete has Cancel action');
check($xp->query('//dialog[@id="delete-user-dialog"]//button[@type="submit" and text()="Delete"]')->length === 1, 'Delete has confirmation action');
check($xp->query('//dialog[@id="delete-user-dialog"]//input[@name="current_password" and @required]')->length === 1, 'Existing password confirmation retained');

$role = AdminSettingsService::saveRole(1, 0, ['name'=>'Modal Role','permissions'=>['dashboard','reports'],'scope'=>'own']);
$xp = usersControllerView(3);
foreach (['add-user-dialog','edit-user-dialog'] as $dialog) {
    check($xp->query('//dialog[@id="'.$dialog.'"]//select[@name="role_id"]/option[@value="'.$role['id'].'"]')->length === 1, 'New database role appears in '.$dialog);
}
check($xp->query('//dialog[@id="edit-user-dialog" and @data-open-on-load="true"]')->length === 1, 'Existing edit URL opens modal');
check($xp->evaluate('string(//dialog[@id="add-user-dialog"]//input[@name="user_id"]/@value)') === '0', 'Add target remains isolated');
check($xp->query('//dialog[@id="edit-user-dialog"]//input[@name="user_id" and @value="3"]')->length === 2, 'Edit and reset password share intended user');
// Submit the actual modal's public controls through normal service validation.
$post = [];
foreach ($xp->query('//dialog[@id="add-user-dialog"]//input[@type="hidden"]') as $input) { $post[$input->getAttribute('name')] = $input->getAttribute('value'); }
$post += ['full_name'=>'Modal Fixture','username'=>'modal.fixture','role_id'=>(string)$role['id'],'is_active'=>'1','password'=>$password,'password_confirmation'=>$password];
parse_str(http_build_query($post), $post);
$created = AdminSettingsService::saveUser(1, (int)$post['user_id'], $post);
$xp = usersControllerView((int)$created['id']);
check($xp->evaluate('string(//form[@id="edit-user-form"]//select[@name="role_id"]/option[@selected]/@value)') === (string)$role['id'], 'Modal creation persists dynamic assignment');
$post['full_name'] = 'Edited Modal Fixture'; $post['is_active'] = '0';
AdminSettingsService::saveUser(1, (int)$created['id'], $post);
$xp = usersControllerView((int)$created['id']);
check($xp->evaluate('string(//form[@id="edit-user-form"]//input[@name="full_name"]/@value)') === 'Edited Modal Fixture', 'Edited name persists on reopen');
check($xp->evaluate('string(//form[@id="edit-user-form"]//select[@name="is_active"]/option[@selected]/@value)') === '0', 'Edited status persists on reopen');

foreach (['create_user','edit_user','reset_password','delete_user'] as $form) {
    $id = $form === 'create_user' ? 0 : 3;
    $xp = usersControllerView($id, 'Fixture validation error', profile('modal.invalid'), $form);
    $dialog = $form === 'create_user' ? 'add-user-dialog' : ($form === 'delete_user' ? 'delete-user-dialog' : 'edit-user-dialog');
    check($xp->query('//dialog[@id="'.$dialog.'" and @data-open-on-load="true"]//*[@role="alert"]')->length === 1, 'Validation error reopens '.$form);
    check($xp->query('//*[@role="alert"]')->length === 1, 'Validation error appears only inside relevant modal');
    check($xp->query('//dialog//input[@type="password" and @value!=""]')->length === 0, 'Passwords never repopulate');
}
$xp = usersControllerView(0, 'Invalid user', null, 'delete_user');
check($xp->query('//dialog[@data-open-on-load]')->length === 0 && $xp->query('//*[@role="alert"]')->length === 1, 'Invalid target error remains visible without an empty modal');
$pdo->prepare('UPDATE users SET full_name=? WHERE id=3')->execute(['<script>alert("name")</script>']);
$xp = usersControllerView(3, 'Confirmation failed', null, 'delete_user');
check($xp->query('//strong[@data-delete-user-name]/script')->length === 0, 'Delete confirmation escapes user name');
check($xp->evaluate('string(//strong[@data-delete-user-name])') === '<script>alert("name")</script>', 'Delete confirmation includes exact target name');

rejects(fn()=>AdminSettingsService::deleteUser(3,2,$password), 'User Management');
rejects(fn()=>AdminSettingsService::deleteUser(1,1,$password), 'own account');
rejects(fn()=>AdminSettingsService::deleteUser(1,3,'incorrect'), 'incorrect');
check(empty(UserAccess::account(3)['deleted_at']), 'Rejected deletion leaves target unchanged');
$pdo->exec('UPDATE users SET is_active=0 WHERE id=2');
rejects(fn()=>AdminSettingsService::deleteUser(1,1,$password), 'own account');
check(UserAccess::isManager(UserAccess::account(1)), 'Only effective administrator survives deletion attempt');
rejects(fn()=>AdminSettingsService::saveUser(1,1,profile('admin.one','cashier')), 'administrator must');
$pdo->exec('UPDATE users SET is_active=1 WHERE id=2');
$pdo->exec("INSERT INTO password_reset_otps(user_id,is_consumed) VALUES(3,0)");
$version = (int)UserAccess::account(3)['auth_version'];
AdminSettingsService::deleteUser(1,3,$password);
$deleted = UserAccess::account(3);
check(!empty($deleted['deleted_at']) && (int)$deleted['is_active'] === 0 && $deleted['role_id'] === null, 'Deletion disables account and releases role without removing row');
check((int)$deleted['auth_version'] === $version+1, 'Deletion revokes existing sessions');
check((int)$pdo->query('SELECT is_consumed FROM password_reset_otps WHERE user_id=3')->fetchColumn() === 1, 'Deletion invalidates recovery');
check((int)$pdo->query('SELECT amount FROM history WHERE user_id=3')->fetchColumn() === 12345, 'Historical reference and amount preserved');
rejects(fn()=>AdminSettingsService::saveUser(1,0,profile('cashier.one')+['password'=>$password,'password_confirmation'=>$password]), 'already in use');

foreach (['--delete-success'=>303,'--delete-csrf'=>403,'--delete-get'=>405,'--delete-denied'=>403,'--delete-self'=>400,'--delete-bad-password'=>400,'--delete-protected'=>400] as $mode=>$status) {
    $process = proc_open([PHP_BINARY,__DIR__.'/user_management_test.php',$mode], [1=>['pipe','w'],2=>['pipe','w']], $pipes);
    check(is_resource($process), 'HTTP guard probe starts');
    $output = stream_get_contents($pipes[1]); $errors = stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]); $exit = proc_close($process);
    check($exit === 0 && $errors === '' && str_contains($output, 'HTTP '.$status.'; history=12345'), 'Delete endpoint guard/status/history: '.$mode);
    if ($mode === '--delete-protected') { check(str_contains($output, 'The protected Administrator account cannot be deleted.'), 'Direct request enforces protected Administrator deletion guard'); }
    if ($status === 400) {
        check(str_contains($output, 'id="delete-user-dialog" aria-labelledby="delete-user-dialog-title" aria-describedby="delete-user-description" data-open-on-load="true"'), 'Failed endpoint confirmation reopens Delete dialog');
    }
}
