<?php
declare(strict_types=1);

/** Official business-supplied image only. No QR generation or wallet credentials. */
final class GCashMerchantService
{
    public const REVIEW_CHANGED = 'GCash merchant information changed. Please review the updated payment details before scanning the QR.';
    private const TYPES = ['image/png'=>'png', 'image/jpeg'=>'jpg', 'image/webp'=>'webp'];
    private string $directory;
    public function __construct() { $this->directory = APP_ROOT . '/storage/settings/gcash'; }
    /** Optional counter-verification label; legacy image files never gate checkout. */
    public function verificationInformation(): array
    {
        $empty = ['merchant_name'=>'', 'reference_label'=>''];
        $path = $this->directory . '/merchant.json';
        if (!is_file($path) || !is_readable($path) || is_link($path)) { return $empty; }
        try { $data = json_decode((string)file_get_contents($path), true, 32, JSON_THROW_ON_ERROR); }
        catch (Throwable $e) { return $empty; }
        if (!is_array($data)) { return $empty; }
        foreach (['merchant_name'=>150, 'reference_label'=>100] as $key=>$max) {
            $value = $data[$key] ?? '';
            if (is_string($value) && mb_check_encoding($value, 'UTF-8') && mb_strlen($value) <= $max
                && !preg_match('/[\x00-\x1F\x7F]/', $value)) { $empty[$key] = trim($value); }
        }
        return $empty;
    }
    public function load(): array
    {
        $path = $this->directory . '/merchant.json';
        if (!is_file($path)) { return ['merchant_name'=>'', 'reference_label'=>'', 'image'=>null, 'version'=>'']; }
        $data = json_decode((string)file_get_contents($path), true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($data) || !is_string($data['merchant_name'] ?? null) || !is_string($data['reference_label'] ?? null)
            || !is_string($data['image'] ?? null) || !preg_match('/^[a-f0-9]{32}\.(?:png|jpg|webp)$/D', $data['image'])) {
            throw new RuntimeException('GCash merchant settings are invalid.');
        }
        $file = $this->directory . '/' . $data['image'];
        if (!is_file($file) || is_link($file) || !is_string($data['image_sha256'] ?? null)
            || !hash_equals($data['image_sha256'], hash_file('sha256', $file))) {
            throw new RuntimeException('GCash merchant QR image is unavailable.');
        }
        $data['version'] = hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
        return $data;
    }
    public function ready(): array
    {
        $data = $this->load();
        if ($data['image'] === null || trim($data['merchant_name']) === '') {
            throw new InvalidArgumentException('GCash merchant QR has not been configured.');
        }
        return $data;
    }
    public function image(): array
    {
        $data = $this->ready();
        return ['path'=>$this->directory.'/'.$data['image'], 'mime'=>array_search(pathinfo($data['image'],PATHINFO_EXTENSION),self::TYPES,true),
            'size'=>filesize($this->directory.'/'.$data['image']), 'version'=>$data['version']];
    }

    /** Return verified bytes from exactly the reviewed configuration, never a newer image. */
    public function reviewedImage(string $version, string $filename, string $sha256): array
    {
        $data = $this->ready();
        if (!hash_equals($data['version'], $version) || $data['image'] !== $filename
            || !hash_equals($data['image_sha256'], $sha256)) {
            throw new InvalidArgumentException(self::REVIEW_CHANGED);
        }
        // Verify the bytes that will actually be sent, rather than checking a path then reopening it.
        $bytes = file_get_contents($this->directory . '/' . $data['image']);
        if (!is_string($bytes) || strlen($bytes) > 2 * 1024 * 1024
            || !hash_equals($sha256, hash('sha256', $bytes))) {
            throw new RuntimeException('Merchant QR integrity verification failed.');
        }
        $extension = pathinfo($data['image'], PATHINFO_EXTENSION);
        return ['bytes'=>$bytes, 'size'=>strlen($bytes), 'extension'=>$extension,
            'mime'=>array_search($extension, self::TYPES, true), 'version'=>$data['version']];
    }
    public function save(int $adminId, array $input, array $file): array
    {
        UserAccess::requirePermission($adminId, 'settings');
        if (!array_key_exists('reference_label', $input)) { $input['reference_label'] = ''; }
        foreach (['merchant_name'=>150,'reference_label'=>100] as $key=>$max) {
            if (!is_string($input[$key] ?? null) || mb_strlen(trim($input[$key])) > $max || preg_match('/[\x00-\x1F\x7F]/', $input[$key])) {
                throw new InvalidArgumentException('Enter a valid merchant name and optional account label.');
            }
        }
        $name = trim($input['merchant_name']); $label = trim($input['reference_label']);
        if ($name === '') { throw new InvalidArgumentException('Merchant display name is required.'); }
        $error = $file['error'] ?? UPLOAD_ERR_NO_FILE;
        if (!is_int($error)) { throw new InvalidArgumentException('Invalid merchant QR upload.'); }
        $upload = null;
        if ($error !== UPLOAD_ERR_NO_FILE) {
            $original = $file['name'] ?? '';
            if ($error !== UPLOAD_ERR_OK || !is_string($file['tmp_name'] ?? null) || !is_uploaded_file($file['tmp_name'])
                || !is_string($original) || (preg_match('/[\x00-\x1F\x7F]/', $original) || str_contains($original, chr(47)) || str_contains($original, chr(92)))
                || !in_array(strtolower(pathinfo($original,PATHINFO_EXTENSION)),['png','jpg','jpeg','webp'],true)) {
                throw new InvalidArgumentException('Upload an official merchant QR as PNG, JPG or WebP.');
            }
            $size = filesize($file['tmp_name']); $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']); $image = @getimagesize($file['tmp_name']);
            if (!$size || $size > 2*1024*1024 || !isset(self::TYPES[$mime]) || !$image || $image['mime'] !== $mime
                || $image[0] < 1 || $image[1] < 1 || $image[0] > 4096 || $image[1] > 4096 || $image[0]*$image[1] > 12000000
                || !in_array(strtolower(pathinfo($original,PATHINFO_EXTENSION)), $mime==='image/jpeg'?['jpg','jpeg']:[self::TYPES[$mime]],true)) {
                throw new InvalidArgumentException('Choose a valid merchant QR image up to 2 MB, 4096 pixels per side and 12 megapixels.');
            }
            $upload = ['temporary'=>$file['tmp_name'], 'extension'=>self::TYPES[$mime]];
        }
        if (!is_dir($this->directory) && !mkdir($this->directory,0700,true) && !is_dir($this->directory)) { throw new RuntimeException('Merchant QR storage is unavailable.'); }
        $lock = fopen($this->directory.'/.lock','c+'); if (!$lock) { throw new RuntimeException('Merchant QR storage is unavailable.'); }
        $newFile = null; $temporary = null;
        try {
            if (!flock($lock,LOCK_EX)) { throw new RuntimeException('Merchant QR settings are busy.'); }
            $current = $this->load();
            if ($upload === null && $current['image'] === null) { throw new InvalidArgumentException('An official merchant QR image is required.'); }
            $filename = $current['image'];
            if ($upload !== null) {
                $filename=bin2hex(random_bytes(16)).'.'.$upload['extension']; $newFile=$this->directory.'/'.$filename;
                if (!move_uploaded_file($upload['temporary'],$newFile)) { throw new RuntimeException('Unable to store merchant QR.'); }
            }
            $metadata=$this->directory.'/merchant.json';
            if (is_file($metadata)) { if (!copy($metadata,$this->directory.'/merchant-'.gmdate('YmdHis').'-'.bin2hex(random_bytes(6)).'.json')) { throw new RuntimeException('Unable to back up merchant settings.'); } }
            $data=['merchant_name'=>$name,'reference_label'=>$label,'image'=>$filename,'image_sha256'=>hash_file('sha256',$this->directory.'/'.$filename)];
            $bytes=json_encode($data,JSON_THROW_ON_ERROR).PHP_EOL; $temporary=tempnam($this->directory,'.merchant-');
            if ($temporary===false || file_put_contents($temporary,$bytes,LOCK_EX)!==strlen($bytes) || !rename($temporary,$metadata)) { throw new RuntimeException('Unable to save merchant settings.'); }
            $newFile=null;
            return $this->ready();
        } finally {
            if ($newFile!==null && is_file($newFile)) { unlink($newFile); }
            if (is_string($temporary) && is_file($temporary)) { unlink($temporary); }
            flock($lock,LOCK_UN); fclose($lock);
        }
    }
}
