<?php
declare(strict_types=1);

/** Self-profile storage and upload validation; the controller fixes the session-owned account. */
final class AdminProfileService
{
    private string $directory;
    private const TYPES = ['image/jpeg'=>'jpg', 'image/png'=>'png', 'image/webp'=>'webp'];
    public function __construct(?string $directory = null)
    {
        $this->directory = $directory ?? APP_ROOT . '/storage/profiles';
    }
    private function requireAccount(int $id): array
    {
        return UserAccess::requireAccount($id);
    }
    private function folder(int $id): string { return $this->directory . '/' . $id; }
    private function filename(int $id): ?string
    {
        $file = $this->folder($id) . '/profile.json';
        if (!file_exists($file)) { return null; }
        if (!is_file($file)) { throw new RuntimeException('Profile storage is unavailable.'); }
        $data = json_decode((string)file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($data) || !array_key_exists('picture', $data) || ($data['picture'] !== null && (!is_string($data['picture']) || !preg_match('/^[a-f0-9]{32}\.(?:jpg|png|webp)$/D', $data['picture'])))) {
            throw new RuntimeException('Invalid saved profile picture.');
        }
        return $data['picture'];
    }
    private function image(int $id): ?array
    {
        $name = $this->filename($id);
        if ($name === null) { return null; }
        $file = $this->folder($id) . '/' . $name;
        if (!is_file($file) || is_link($file)) { return null; }
        $mime = array_search(pathinfo($name, PATHINFO_EXTENSION), self::TYPES, true);
        return ['path'=>$file, 'mime'=>$mime, 'token'=>pathinfo($name, PATHINFO_FILENAME), 'size'=>filesize($file)];
    }
    public function load(int $actorId): array
    {
        $actor = $this->requireAccount($actorId);
        $image = $this->image($actorId);
        return ['full_name'=>$actor['full_name'], 'username'=>$actor['username'], 'picture_token'=>$image['token'] ?? null];
    }
    public function picture(int $actorId): ?array
    {
        $this->requireAccount($actorId);
        return $this->image($actorId);
    }
    private function upload(array $file): ?array
    {
        $error = $file['error'] ?? UPLOAD_ERR_NO_FILE;
        if (!is_int($error)) { throw new InvalidArgumentException('The profile picture upload is invalid.'); }
        if ($error === UPLOAD_ERR_NO_FILE) { return null; }
        if (in_array($error, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) { throw new InvalidArgumentException('Profile pictures must be no larger than 2 MB.'); }
        if ($error !== UPLOAD_ERR_OK || !is_string($file['tmp_name'] ?? null) || !is_uploaded_file($file['tmp_name'])) {
            throw new InvalidArgumentException('The profile picture could not be uploaded. Please choose the image again.');
        }
        $name = $file['name'] ?? '';
        if (!is_string($name) || preg_match('/[\\\\\/\x00-\x1F\x7F]/', $name) || !in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), ['jpg','jpeg','png','webp'], true)) {
            throw new InvalidArgumentException('Choose a JPG, PNG or WebP profile picture.');
        }
        $size = filesize($file['tmp_name']);
        if ($size === false || $size < 1 || $size > 2 * 1024 * 1024) { throw new InvalidArgumentException('Profile pictures must be no larger than 2 MB.'); }
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
        $info = @getimagesize($file['tmp_name']);
        if (!is_string($mime) || !isset(self::TYPES[$mime]) || !$info || ($info['mime'] ?? '') !== $mime
            || $info[0] < 1 || $info[1] < 1 || $info[0] > 4096 || $info[1] > 4096 || $info[0] * $info[1] > 12000000) {
            throw new InvalidArgumentException('Choose a valid JPG, PNG or WebP image, up to 4096 pixels per side and 12 megapixels.');
        }
        return ['temporary'=>$file['tmp_name'], 'extension'=>self::TYPES[$mime]];
    }
    private function atomic(string $file, string $bytes): void
    {
        $temporary = @tempnam(dirname($file), '.profile-');
        if ($temporary === false) { throw new RuntimeException('Profile storage is unavailable.'); }
        try {
            if (file_put_contents($temporary, $bytes, LOCK_EX) !== strlen($bytes) || !@rename($temporary, $file)) {
                throw new RuntimeException('Unable to save the profile picture.');
            }
        } finally { if (is_file($temporary)) { unlink($temporary); } }
    }
    public function save(int $actorId, array $input, array $file = []): array
    {
        $actor = $this->requireAccount($actorId);
        $name = $input['full_name'] ?? '';
        if (!is_string($name) || trim($name) === '' || mb_strlen(trim($name)) > 150 || preg_match('/[\x00-\x1F\x7F]/', $name)) {
            throw new InvalidArgumentException('Display name is required and must be at most 150 characters.');
        }
        $name = trim($name);
        $remove = $input['remove_picture'] ?? '0';
        if (!is_string($remove) || !in_array($remove, ['0','1'], true)) { throw new InvalidArgumentException('The profile picture choice is invalid.'); }
        $upload = $this->upload($file);
        if ($remove === '1' && $upload !== null) { throw new InvalidArgumentException('Choose a new picture or remove the current picture, then save.'); }
        $folder = $this->folder($actorId);
        if (!is_dir($folder) && !@mkdir($folder,0700,true) && !is_dir($folder)) { throw new RuntimeException('Profile storage is unavailable.'); }
        $lock = @fopen($folder . '/.profile.lock','c+b');
        if (!$lock) { throw new RuntimeException('Unable to lock profile settings.'); }
        $pdo = get_db_connection(); $newFile = null; $metadataChanged = false; $metadata = $folder . '/profile.json'; $previous = null;
        try {
            if (!flock($lock, LOCK_EX)) { throw new RuntimeException('Unable to lock profile settings.'); }
            $filename = $this->filename($actorId);
            $previous = is_file($metadata) ? file_get_contents($metadata) : null;
            if ($previous === false) { throw new RuntimeException('Unable to back up profile settings.'); }
            $pdo->beginTransaction();
            $q=$pdo->prepare('SELECT username FROM users WHERE id=? AND is_active=1 FOR UPDATE'); $q->execute([$actorId]);
            $username=$q->fetchColumn();
            if ($username === false) { throw new InvalidArgumentException('An active account is required.'); }
            UserAccess::requireAccount($actorId);
            if ($upload !== null) {
                $filename=bin2hex(random_bytes(16)).'.'.$upload['extension']; $newFile=$folder.'/'.$filename;
                if (!move_uploaded_file($upload['temporary'],$newFile)) { throw new RuntimeException('Unable to store the profile picture.'); }
            } elseif ($remove === '1') { $filename=null; }
            $q=$pdo->prepare('UPDATE users SET full_name=? WHERE id=?'); $q->execute([$name,$actorId]);
            if ($upload !== null || $remove === '1') {
                if ($previous !== null) {
                    $history=$folder.'/history';
                    if (!is_dir($history) && !@mkdir($history,0700) && !is_dir($history)) { throw new RuntimeException('Unable to back up profile settings.'); }
                    if (file_put_contents($history.'/profile-'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(6)).'.json',$previous,LOCK_EX)!==strlen($previous)) { throw new RuntimeException('Unable to back up profile settings.'); }
                }
                $this->atomic($metadata,json_encode(['picture'=>$filename,'updated_at'=>date(DATE_ATOM)],JSON_THROW_ON_ERROR).PHP_EOL); $metadataChanged=true;
            }
            $pdo->commit();
            // Previous pictures remain private alongside backed-up metadata for reversibility.
            return ['full_name'=>$name,'username'=>$username,'picture_token'=>$filename===null?null:pathinfo($filename,PATHINFO_FILENAME)];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            if ($metadataChanged) {
                if ($previous === null) { if (is_file($metadata)) { unlink($metadata); } }
                else { $this->atomic($metadata,$previous); }
            }
            if ($newFile !== null && is_file($newFile)) { unlink($newFile); }
            throw $e;
        } finally { flock($lock,LOCK_UN); fclose($lock); }
    }
}
