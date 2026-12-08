<?php
declare(strict_types=1);
require_once __DIR__.'/../Services/GCashMerchantService.php';
final class GCashSettingsController
{
    private function guard(string $method):int
    {
        RoleMiddleware::requireAccess();header('Cache-Control: no-store, private');header('X-Content-Type-Options: nosniff');
        if(($_SERVER['REQUEST_METHOD']??'GET')!==$method){header('Allow: '.$method);http_response_code(405);exit('Method not allowed.');}
        $actor=UserAccess::requireAccount((int)($_SESSION['user_id']??0));return (int)$actor['id'];
    }
    private function show(string $error='',?array $submitted=null):void
    {
        $title='Payment Settings / GCash';$page='payments';$csrfToken=generate_csrf_token();
        $merchantPreview=(new GCashMerchantService())->load();
        $values=$submitted??$merchantPreview;
        require APP_ROOT.'/app/Views/admin/settings/layout.php';
    }
    public function index():void
    {
        $this->guard('GET');
        try{$this->show();}catch(Throwable $e){error_log('GCash settings read failed: '.get_class($e));http_response_code(503);echo 'Merchant settings are temporarily unavailable.';}
    }
    public function save():void
    {
        $actor=$this->guard('POST');
        try{if(!is_string($_POST['csrf_token']??null)){throw new InvalidArgumentException('Invalid security token.');}validate_csrf_token($_POST['csrf_token']);}
        catch(InvalidArgumentException $e){http_response_code(403);exit('Invalid security token.');}
        try{
            $file=$_FILES['merchant_qr']??[];if(!is_array($file)){throw new InvalidArgumentException('Invalid merchant QR upload.');}
            (new GCashMerchantService())->save($actor,$_POST,$file);
            flash_message('success','Merchant QR saved. This does not activate GCash collection.');header('Location: '.app_url('admin/settings/store/gcash'),true,303);exit;
        }catch(InvalidArgumentException $e){http_response_code(400);$error=$e->getMessage();}
        catch(Throwable $e){error_log('Merchant QR save failed: '.get_class($e));http_response_code(503);$error='Merchant settings could not be saved.';}
        $this->show($error,['merchant_name'=>is_string($_POST['merchant_name']??null)?mb_substr($_POST['merchant_name'],0,150):'', 'reference_label'=>is_string($_POST['reference_label']??null)?mb_substr($_POST['reference_label'],0,100):'', 'image'=>null]);
    }
    public function image():void
    {
        $this->guard('GET');
        try{$image=(new GCashMerchantService())->image();header('Content-Type: '.$image['mime']);header('Content-Length: '.$image['size']);header("Content-Security-Policy: default-src 'none'; sandbox");readfile($image['path']);exit;}
        catch(Throwable $e){http_response_code(404);exit('Merchant QR is not configured.');}
    }
}
